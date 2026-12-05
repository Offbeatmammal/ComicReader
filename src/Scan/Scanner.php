<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Config;
use ComicReader\Db;
use ComicReader\Images;
use ComicReader\Contents\Story;
use ComicReader\Imprint;

/**
 * Scans one imprint's library folder: unpacks each issue, reads its pages (OCR), splits them into stories, asks the
 * model about anything doubtful, and writes {index}/issues/NNNN.json for the importer, with thumbnails beside it.
 *
 * An issue is scanned again only when its file changes or the scanner itself does (version()), and OCR is cached,
 * so a nightly run over a large library takes minutes once the first scan is done.
 */
final class Scanner
{
    private const int THUMB_WIDTH = 240;

    /** @var callable(string): void */
    private $log;

    public function __construct(
        private readonly Imprint $imprint,
        private readonly Archive $archive,
        private readonly TextReader $ocr,
        private readonly ?PageJudge $judge = null,
        private readonly string $prompt = '',
        ?callable $log = null,
        /** asked only about the flags $judge leaves: a larger (cloud) model as the last line before a person */
        private readonly ?PageJudge $fallback = null,
        /** @var list<string> series names the site has for this imprint, for reading an issue's own contents page */
        private readonly array $knownSeries = [],
        /** what people fixed by hand on the site: story lengths, title-page words, scanner pages */
        private readonly Learned $learned = new Learned(),
    ) {
        $this->log = $log ?? static fn(string $m) => null;
    }

    /** A scanner set up from config.php: Tesseract for OCR, and Ollama for the second pass when it is configured. */
    public static function fromConfig(Config $config, Imprint $imprint, bool $useModel = true, ?callable $log = null): self
    {
        $o = $useModel ? $config->ollama : null;
        // the fallback is a model name on the same Ollama, or its own ['model', 'url', 'api_key'] (the cloud API)
        $ollama = fn(string|array|null $m) => $m === null ? null : new Ollama(
            (is_array($m) ? $m['url'] ?? null : null) ?? $o['url'] ?? 'http://127.0.0.1:11434', is_array($m) ? $m['model'] : $m,
            $o['timeout'] ?? 300, $o['options'] ?? ['temperature' => 0], (is_array($m) ? $m['api_key'] ?? null : null) ?? $o['api_key'] ?? null);
        $judge = $ollama($o['model'] ?? null);
        $prompt = $judge === null ? '' : (string) file_get_contents($config->prompt);
        try { // the names people use on the site (renames included), to spell a contents page's names the same way
            $pdo = Db::open($config);
            $known = array_column(Db::all($pdo, 'SELECT s.name FROM series s JOIN imprint m ON m.id = s.imprint_id
                WHERE m.code = ?', [$imprint->code]), 'name');
            $learned = Learned::fromDb($pdo, $imprint);
        } catch (\PDOException) {
            [$known, $learned] = [[], new Learned()];
        }
        return new self($imprint, new Archive($config->bsdtar, $config->pdftoppm),
            new Tesseract($config->tesseract, $config->ocrLanguage), $judge, $prompt, $log, $ollama($o['fallback'] ?? null), $known, $learned);
    }

    /**
     * @param list<int>|null $only issue numbers to scan, or null for all
     * @return array{scanned: int, unchanged: int, review: int, errors: list<string>}
     */
    public function run(bool $force = false, ?array $only = null): array
    {
        $files = self::files($this->imprint);
        if ($only !== null) {
            $files = array_intersect_key($files, array_flip($only));
        }
        $result = ['scanned' => 0, 'unchanged' => 0, 'review' => 0, 'errors' => []];
        $progress = ['stage' => 'scanning', 'done' => 0, 'total' => count($files), 'started' => time(), 'errors' => 0];
        $this->progress($progress);
        foreach ($files as $number => $file) {
            try {
                if (!$force && !$this->changed($number, $file)) {
                    $result['unchanged']++;
                } else {
                    $this->progress($progress); // as each issue starts too, so Status shows a long one is still going
                    $issue = $this->scan($number, $file);
                    $result['scanned']++;
                    ($this->log)(sprintf('%s %s: %d pages, %s', $this->imprint->code, $number, count($issue['pages']),
                        $issue['flags'] ? count($issue['flags']) . ' flags' : 'ok'));
                }
            } catch (\Throwable $e) {
                $result['errors'][] = "$file: {$e->getMessage()}";
                $progress['errors']++;
                ($this->log)("$file: ERROR {$e->getMessage()}");
            }
            $progress['done']++;
            $this->progress($progress);
        }
        foreach (glob($this->imprint->index . '/issues/*.json') ?: [] as $path) {
            $result['review'] += (int) (json_decode((string) file_get_contents($path), true)['status'] === 'review');
        }
        $this->progress(['stage' => 'finished', 'review' => $result['review']] + $progress);
        return $result;
    }

    /**
     * The issues in the library: issue number => path relative to the library folder. Numbers come from the file
     * names (the last number outside brackets), or from lines "file name = number" in {index}/issues.txt.
     * @return array<int, string>
     */
    public static function files(Imprint $imprint): array
    {
        $root = $imprint->library;
        if (!is_dir($root)) {
            throw new \RuntimeException("Library folder not found: $root");
        }
        $fixed = [];
        foreach (@file($imprint->index . '/issues.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('/^(.+?)\s*=\s*(\d+)\s*$/', $line, $m)) {
                $fixed[$m[1]] = (int) $m[2];
            }
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (!in_array(strtolower($f->getExtension()), Archive::EXTENSIONS, true) || str_starts_with($f->getFilename(), '.')) {
                continue;
            }
            $number = $fixed[$f->getFilename()] ?? self::numberOf($f->getFilename(), $imprint->numbering);
            if ($number !== null) {
                $files[$number] ??= substr($f->getPathname(), strlen($root) + 1);
            }
        }
        ksort($files);
        return $files;
    }

    public static function numberOf(string $file, string $numbering = 'plain'): ?int
    {
        $stem = (string) preg_replace('/\([^)]*\)|\[[^]]*\]/', ' ', pathinfo($file, PATHINFO_FILENAME));
        if ($numbering === 'volume' && preg_match('/\bv(?:ol(?:ume)?)?\.?\s*(\d+)\D+(\d+)/i', $stem, $m)) {
            return (int) $m[1] * 1000 + (int) $m[2];
        }
        // "Title 12b - Annual 2002": an annual or special filed after issue 12, an issue of its own read after it
        if (preg_match('/(?<!\w)(\d{1,4})b(?:\s+-\s+.*)?$/i', trim($stem), $m)) {
            return \ComicReader\Numbering::EXTRA + (int) $m[1];
        }
        return preg_match_all('/\d+/', $stem, $m) ? (int) end($m[0]) : null;
    }

    /**
     * The one story of a single-story run, from its file name: "Star Patrol - The Lost Moon 03.cbz" is series Star
     * Patrol, story The Lost Moon, so stories of one character in separate runs read on from each other.
     */
    public static function storyFromName(string $file): Story
    {
        $stem = pathinfo($file, PATHINFO_FILENAME);
        $stem = trim((string) preg_replace('/\([^)]*\)|\[[^]]*\]|[\s_-]*(?:(?:v|vol|no|issue|#)\.?\s*)?\d+\s*$/i', '', $stem));
        if ($stem === strtolower($stem)) {
            $stem = ucwords(str_replace(['_', '-'], ' ', $stem));
        }
        if (preg_match('/^(.+?)\s+-\s+(.+)$/', $stem, $m)) {
            return new Story($m[1], $m[2]);
        }
        if (preg_match('/^(.+?)\s+((?:19|20)\d\d)$/', $stem, $m)) {
            return new Story($m[1], "$m[1] ($m[2])");
        }
        return new Story($stem ?: 'Untitled', $stem ?: 'Untitled');
    }

    /** Has the file, or the scanner, changed since the issue was last scanned? */
    private function changed(int $number, string $file): bool
    {
        $old = json_decode((string) @file_get_contents($this->path('issues', $number, 'json')), true);
        $path = $this->imprint->library . '/' . $file;
        return !is_array($old) || $old['file'] !== $file || $old['size'] !== filesize($path)
            || $old['mtime'] !== filemtime($path) || ($old['version'] ?? '') !== $this->version()
            || ($old['learned'] ?? '') !== $this->learned->signature($number); // adverts marked nearby since
    }

    /** Changes with the scanner's code and the prompt, so changing either re-classifies every issue. */
    public function version(): string
    {
        $code = implode('', array_map('file_get_contents', glob(__DIR__ . '/*.php') ?: []));
        return substr(sha1($code . ($this->judge?->model() ?? '') . $this->prompt), 0, 12);
    }

    /** Scan one issue and write its index file. */
    public function scan(int $number, string $file): array
    {
        $path = $this->imprint->library . '/' . $file;
        $dir = sys_get_temp_dir() . '/comicreader-scan-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            $pages = $this->read($number, $file, $path, $dir);
            $stories = $this->imprint->contents?->stories($number);
            $many = $this->imprint->stories === 'many';
            $listed = [];
            $headings = [...IssueList::HEADINGS, ...$this->imprint->listHeadings];
            if ($many && !$stories) { // no contents source knows it: the issue's own contents page, if it has one
                $listed = IssueList::read($pages, $headings, $this->knownSeries, IssueList::aliases($this->listAliases($number)));
                $stories = $listed ?: $stories;
            } elseif ($many) { // both: learn what the page calls each series, for the issues that have only the page
                $this->listAliases($number, IssueList::learn($pages, $headings, $stories));
            }
            $expected = $many ? $stories ?? [] : [$stories[0] ?? self::storyFromName($file)];
            $titleWords = Learned::USE_TITLE_WORDS ? $this->learned->titleWords($number) : [];
            $panels = $many ? $this->panels($pages, $expected, $headings) : [];
            $lengths = $this->learned->lengths($expected, $number);
            $cut = function (array $reads) use ($pages, $expected, $number, $many, $stories, $listed, $titleWords, $lengths, $panels): array {
                Features::measure($pages, $expected, $titleWords);
                $segmenter = new Segmenter($pages, $expected, $number, $reads, $lengths, $panels);
                $result = $many ? $segmenter->segment() : $segmenter->singleStory();
                if ($many && $stories === null && $this->imprint->contents !== null) {
                    $result['flags'][] = 'no contents list';
                }
                if ($listed) { // read from the page, so worth a look; one tap confirms it on the site
                    $result['flags'][] = IssueList::FLAG;
                    $result['notes'][] = 'contents from the issue’s own list: ' . implode(', ', array_map(
                        fn(Story $s) => $s->series . ($s->title !== '' ? " // {$s->title}" : ''), $listed));
                }
                foreach ($pages as $p) {
                    if ($p->unreadable !== null) {
                        $result['flags'][] = "page {$p->index} unreadable ({$p->unreadable})";
                    }
                }
                return $result;
            };
            $result = $cut([]);
            $suggestions = [];
            $version = $this->version();
            $reads = [];
            if ($this->judge !== null && $many && $result['groups']) {
                // every run's edges, not only flagged pages: most cuts people fix had no flag near them
                $edges = new Reviewer($this->judge, $this->prompt, $this->path('answers', $number, 'json'));
                $edges->edges($pages, $expected, $result['groups'], $dir);
                if ($reads = $edges->answers()) {
                    $result = $cut($reads);
                }
                if ($result['flags'] && !$edges->stopped) { // still flagged: every page, once (answers are cached)
                    $edges->edges($pages, $expected, $result['groups'], $dir, every: true);
                    $result = $cut($reads = $edges->answers());
                }
                $version = $edges->stopped ? '' : $version; // try the model again on the next run
            }
            if ($this->judge !== null && $result['flags']) {
                $reviewer = new Reviewer($this->judge, $this->prompt, $this->path('answers', $number, 'json'));
                $first = $result;
                $edgeReads = $reads;
                $suggestions = $reviewer->review($pages, $expected, $result, $dir);
                // Cut the issue again with what the model saw: a start it read two pages early, or two stories
                // printed in another order, moves every boundary it touches, not just the flagged one.
                if ($many && !$reviewer->stopped && $result['flags'] && ($reads = $reviewer->answers())) {
                    $again = $cut($reads);
                    $second = new Reviewer($this->judge, $this->prompt, $this->path('answers', $number, 'json'));
                    $more = $second->review($pages, $expected, $again, $dir);
                    if (count($again['flags']) <= count($result['flags'])) {
                        [$result, $suggestions] = [$again, $more];
                    } else {
                        $cut($edgeReads); // the pages carry the cut they were given: put the first one back
                        $result = $first;
                        $suggestions = $reviewer->review($pages, $expected, $result, $dir);
                    }
                    $reviewer = $second->stopped ? $second : $reviewer;
                }
                if ($this->fallback !== null && !$reviewer->stopped && $result['flags']) {
                    $last = new Reviewer($this->fallback, $this->prompt, $this->path('answers', $number, 'json'));
                    $suggestions = [...$suggestions, ...$last->review($pages, $expected, $result, $dir)];
                    $reviewer = $last;
                }
                if ($reviewer->stopped) {
                    $version = ''; // try the model again on the next run
                }
            }
        } finally {
            self::remove($dir);
        }
        $suggestionFile = $this->path('suggestions', $number, 'txt');
        if ($suggestions) {
            self::write($suggestionFile, implode("\n", $suggestions) . "\n");
        } elseif (is_file($suggestionFile)) {
            unlink($suggestionFile);
        }
        $issue = [
            'number' => $number, 'file' => $file, 'size' => filesize($path), 'mtime' => filemtime($path),
            'version' => $version, 'learned' => $this->learned->signature($number), 'status' => $result['flags'] ? 'review' : 'auto',
            'flags' => array_values($result['flags']), 'notes' => $result['notes'],
            'contents' => $stories === null ? null : array_map(fn(Story $s) => $s->toArray(), $stories),
            'pages' => array_map(fn(Page $p) => $this->pageRow($p, $expected, $result['groups']), $pages),
        ];
        self::write($this->path('issues', $number, 'json'), json_encode($issue, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $issue;
    }

    /**
     * Unpack, measure, thumbnail and OCR every page. OCR is kept per issue, keyed by page name, and thrown away
     * when the file changes.
     * @return list<Page>
     */
    private function read(int $number, string $file, string $path, string $dir): array
    {
        $cacheFile = $this->path('ocr', $number, 'json');
        $cache = json_decode((string) @file_get_contents($cacheFile), true);
        $source = [$file, filesize($path)];
        if (!is_array($cache) || $cache['source'] !== $source) {
            $cache = ['source' => $source, 'pages' => []];
        }
        $pages = [];
        foreach ($this->archive->unpack($path, $dir) as $i => $name) {
            $image = "$dir/$name";
            $size = @getimagesize($image);
            [$w, $h] = $size ? [$size[0], $size[1]] : [$pages[$i - 1]->width ?? 1000, $pages[$i - 1]->height ?? 1400];
            $page = new Page($i, $name, $w, $h, $w > $h * 1.05, unreadable: $size ? null : 'not an image');
            try {
                $cache['pages'][$name] ??= array_map(fn(Word $w) => $w->toArray(), $this->ocr->read($image, $page->spread));
                $this->thumb($image, $this->thumbPath($number, $i));
            } catch (\Throwable $e) { // one bad page must not lose the issue
                $cache['pages'][$name] ??= [];
                $page->unreadable ??= $e->getMessage();
            }
            $page->words = array_map(Word::fromArray(...), $cache['pages'][$name]);
            $pages[] = $page;
        }
        self::write($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->markHalves($number, $pages);
        foreach ($pages as $p) { // a scan group's credit page people have marked before, whatever this file is called
            $p->tagImage = $this->learned->isTag($this->thumbPath($number, $p->index));
            $p->seenAd = $this->learned->seenAd($number, $this->thumbPath($number, $p->index)); // and an advert
        }
        return $pages;
    }

    /**
     * A spread scanned again as its two halves, just after it, just before or around it: compared on the thumbnails at
     * 24x32 grey, each half against the stretch of the spread its own shape covers, wherever across the spread it fits
     * best (halves are often scanned a little wider than half, and lighter). A true half differs by 0-21 (of 255), any
     * other page by 26 or more. Then a spread scanned only as its halves, with a smaller scan of its middle between them:
     * the left half gets $pair, and the right half and the middle become halves of it.
     * @param list<Page> $pages
     */
    private function markHalves(int $number, array $pages): void
    {
        $img = fn(int $i): \GdImage|false => @imagecreatefromjpeg($this->thumbPath($number, $i));
        $fit = function (\GdImage $s, \GdImage $h): array { // [difference, x] of half $h at its best place across $s
            [$w, $ht] = [imagesx($s), imagesy($s)];
            $cw = min($w, max(1, (int) round($ht * imagesx($h) / imagesy($h))));
            $half = Learned::greyOf($h, 0, 0, imagesx($h), imagesy($h), 24, 32);
            $best = [255.0, 0];
            for ($x = 0; $x + $cw <= $w; $x += 4) {
                $best = min($best, [Learned::diff(Learned::greyOf($s, $x, 0, $cw, $ht, 24, 32), $half), $x]);
            }
            return $best;
        };
        foreach ($pages as $i => $p) {
            if (!$p->spread || $p->halfOf !== null || ($s = $img($i)) === false) {
                continue;
            }
            foreach ([[$i + 1, $i + 2], [$i - 2, $i - 1], [$i - 1, $i + 1]] as [$a, $b]) {
                if (isset($pages[$a], $pages[$b]) && !$pages[$a]->spread && !$pages[$b]->spread
                    && $pages[$a]->halfOf === null && $pages[$b]->halfOf === null
                    && ($ia = $img($a)) !== false && ($ib = $img($b)) !== false) {
                    [[$da, $xa], [$db, $xb]] = [$fit($s, $ia), $fit($s, $ib)];
                    if ($da < self::HALF_DIFF && $db < self::HALF_DIFF && $xa < $xb) {
                        $pages[$a]->halfOf = $pages[$b]->halfOf = $i;
                        break;
                    }
                }
            }
        }
        $this->markSplitSpreads($number, $pages);
    }

    private const int HALF_DIFF = 22;

    /**
     * A spread scanned only as its two halves, a smaller scan of its middle between them: the halves' facing edges carry
     * ink to the edge and line up, in their row profiles (correlation >= 0.8 at 80 rows) and their fine detail (>= 0.5
     * at 160 rows). Edges alone match on many ordinary pages (gutters and bleeds line up); the middle scan makes it sure.
     * @param list<Page> $pages
     */
    private function markSplitSpreads(int $number, array $pages): void
    {
        $edge = function (int $i, bool $right, int $rows) use ($number): ?array {
            $img = @imagecreatefromjpeg($this->thumbPath($number, $i));
            if ($img === false) {
                return null;
            }
            $g = Learned::greyOf($img, $right ? imagesx($img) - 2 : 0, 0, 2, imagesy($img), 1, $rows);
            return array_map('floatval', $g);
        };
        $sd = fn(array $a): float => sqrt(array_sum(array_map(fn(float $v) => ($v - array_sum($a) / count($a)) ** 2, $a)) / count($a));
        $corr = function (array $a, array $b) use ($sd): float {
            [$ma, $mb, $sa, $sb] = [array_sum($a) / count($a), array_sum($b) / count($b), $sd($a), $sd($b)];
            return $sa == 0 || $sb == 0 ? 0.0 : array_sum(array_map(fn(float $x, float $y) => ($x - $ma) * ($y - $mb), $a, $b)) / count($a) / $sa / $sb;
        };
        $steps = fn(array $a): array => array_map(fn(float $x, float $y) => $y - $x, array_slice($a, 0, -1), array_slice($a, 1));
        $area = fn(Page $p): int => $p->width * $p->height;
        for ($a = 0; $a + 2 < count($pages); $a++) {
            [$l, $m, $r] = [$pages[$a], $pages[$a + 1], $pages[$a + 2]];
            if ($l->spread || $m->spread || $r->spread || $l->halfOf !== null || $m->halfOf !== null || $r->halfOf !== null
                || !$area($l) || $area($m) >= 0.6 * $area($l) || abs($area($r) - $area($l)) > 0.1 * $area($l)) {
                continue;
            }
            [$ra, $lb] = [$edge($a, true, 80), $edge($a + 2, false, 80)];
            if ($ra === null || $lb === null || $sd($ra) < 40 || $sd($lb) < 40 || $corr($ra, $lb) < 0.8) {
                continue;
            }
            if ($corr($steps($edge($a, true, 160)), $steps($edge($a + 2, false, 160))) >= 0.5) {
                $l->pair = $a + 2;
                $m->halfOf = $r->halfOf = $a;
            }
        }
    }

    /**
     * The pages each panel story ('panel_stories') may go on: those printing its name, then the contents page.
     * @param list<Page> $pages
     * @param list<Story> $expected
     * @return array<int, list<int>> story index => page indexes, best first
     */
    private function panels(array $pages, array $expected, array $headings): array
    {
        $panelNames = array_map(fn(string $n) => Features::norm($n), $this->imprint->panelStories);
        $out = [];
        foreach ($expected as $k => $s) {
            $name = Features::norm($s->series);
            if ($name === '' || !in_array($name, $panelNames, true)) {
                continue;
            }
            $named = array_filter($pages, fn(Page $p) => str_contains(Features::norm($p->text()), $name));
            $contents = array_filter(array_slice($pages, 0, IssueList::LOOK), fn(Page $p) => IssueList::isContentsPage($p, $headings));
            $out[$k] = array_values(array_unique(array_map(fn(Page $p) => $p->index, [...$named, ...$contents])));
        }
        return $out;
    }

    /** @param list<Story> $expected */
    private function pageRow(Page $p, array $expected, array $groups): array
    {
        $joins = $p->kind === 'story' || $p->kind === 'cover'; // a cover can also be its story's first page
        $group = $joins && $p->group !== null ? $groups[$p->group] : null;
        $story = $p->story !== null ? $expected[$p->story] : null;
        $named = $group !== null && $story === null && isset($group['series']);
        return [
            'i' => $p->index, 'name' => $p->name, 'thumb' => sprintf('%03d.jpg', $p->index),
            'w' => $p->width, 'h' => $p->height, 'spread' => $p->spread || $p->pair !== null, 'kind' => $p->kind ?? 'nonstory',
            'series_code' => $story?->seriesCode() ?? ($named ? Story::codeFor($group['series']) : null),
            'series' => $story?->series ?? ($named ? $group['series'] : null),
            'arc' => $story?->title ?? ($named ? $group['title'] : null),
            'episode' => $group['episode'] ?? null,
            'group' => $joins ? $p->group : null,
            'source' => $named && ($group['guess'] ?? false) ? 'guess' : 'auto',
        ] + ($p->halfOf !== null ? ['half_of' => $p->halfOf] : []) // the site hides it from reading
            + ($p->pair !== null ? ['pair' => $p->pair] : []) // its right half: the site shows them side by side
          + ($p->tagImage ? ['markers' => ['scanner image']] : []) // and this, as a page like one people marked
          + ($p->seenAd !== null ? ['seen_ad' => $p->seenAd] : []); // the Importer's second look
    }

    private function thumb(string $image, string $out): void
    {
        if (is_file($out)) {
            return;
        }
        $src = @imagecreatefromstring((string) file_get_contents($image));
        if ($src === false) {
            throw new \RuntimeException('not an image GD can read');
        }
        ob_start();
        imagejpeg(Images::scale($src, self::THUMB_WIDTH), null, 72);
        self::write($out, (string) ob_get_clean());
    }

    private function thumbPath(int $number, int $index): string
    {
        return $this->imprint->thumbPath($number, sprintf('%03d.jpg', $index));
    }

    /**
     * The contents-page pairings learned from the other issues ({index}/list_aliases.json, per issue so a rescan
     * replaces its own); with $pairs, this issue's are stored first.
     * @param list<array{0: string, 1: string}>|null $pairs
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private function listAliases(int $number, ?array $pairs = null): array
    {
        $file = $this->imprint->index . '/list_aliases.json';
        $all = json_decode((string) @file_get_contents($file), true) ?: [];
        if ($pairs !== null && ($all[$number] ?? []) !== $pairs) {
            if ($pairs) {
                $all[$number] = $pairs;
            } else {
                unset($all[$number]);
            }
            ksort($all);
            self::write($file, json_encode($all, JSON_UNESCAPED_UNICODE));
        }
        unset($all[$number]);
        return $all;
    }

    private function path(string $folder, int $number, string $extension): string
    {
        return sprintf('%s/%s/%04d.%s', $this->imprint->index, $folder, $number, $extension);
    }

    private function progress(array $p): void
    {
        $p['updated'] = time();
        $elapsed = $p['updated'] - $p['started'];
        $p['minutes_left'] = $p['done'] && $p['stage'] !== 'finished'
            ? (int) ceil($elapsed / $p['done'] * ($p['total'] - $p['done']) / 60) : 0;
        self::write($this->imprint->index . '/progress.json', json_encode($p));
    }

    private static function write(string $path, string $bytes): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $tmp = $path . '.tmp';
        file_put_contents($tmp, $bytes);
        rename($tmp, $path);
    }

    private static function remove(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
