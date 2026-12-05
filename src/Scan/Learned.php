<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Contents\Story;
use ComicReader\Db;
use ComicReader\Imprint;

/**
 * What people have fixed by hand on the site teaches the scanner about the issues still to come:
 *  - how long each story's last checked episode was, for a story whose contents give no page count;
 *  - the words its checked title pages show (the logo as the OCR misreads it, a strapline), so a title page still
 *    names its story;
 *  - what a scan group's credit page looks like, so the same page in a new issue is a scanner page whatever its file
 *    is called;
 *  - what the adverts people marked look like: a house ad runs for weeks, so the same page in an issue up to
 *    AD_WINDOW away is an advert too (and a checked issue that kept it in a story gets a second look, Importer).
 * "Checked" means set by hand: pages with source 'manual' (editing or verifying an issue sets them).
 */
final class Learned
{
    /** Off: measured on a 2,000-issue library (1,362 checked) it moved checked story pages and fixed none */
    public const bool USE_TITLE_WORDS = false;
    private const int BACK = 4;          // issues back to look for a story's last episode
    private const float TAG_DIFF = 8.0;  // of 255 at 24x32 grey: a credit page repeats within 0-2, other pages 19+
    /** Issues either side whose marked adverts a page is compared with. Measured on a 1,423-issue library: 143 pages
     * matched a marked advert within 8 issues, 130 of them adverts themselves. */
    public const int AD_WINDOW = 8;

    /**
     * @param array<string, array<int, int>> $lengths "code|title" => issue number => pages
     * @param array<int, list<array{0: string, 1: list<string>}>> $starts issue number => [series code, title-page words]
     * @param list<list<int>> $tags credit pages people marked, as 24x32 grey
     * @param array<int, list<array{0: int, 1: list<int>}>> $ads issue number => [page, 24x32 grey] of marked adverts
     */
    public function __construct(
        private readonly array $lengths = [],
        private readonly array $starts = [],
        private readonly array $tags = [],
        private readonly array $ads = [],
    ) {}

    /** Everything checked on the site for one imprint. */
    public static function fromDb(\PDO $pdo, Imprint $imprint): self
    {
        $lengths = $starts = $tags = $ads = [];
        $ocr = [];
        $rows = Db::all($pdo, "SELECT i.number, s.code, a.title, p.entry, p.pos, p.spread, p.source, ep.episode_id
            FROM episode_page ep JOIN episode e ON e.id = ep.episode_id JOIN arc a ON a.id = e.arc_id
            JOIN series s ON s.id = a.series_id JOIN issue i ON i.id = e.issue_id JOIN imprint m ON m.id = i.imprint_id
            JOIN page p ON p.id = ep.page_id
            WHERE m.code = ? AND p.hidden = 0 ORDER BY i.number, p.pos", [$imprint->code]);
        $episodes = [];
        foreach ($rows as $r) {
            $episodes[$r['episode_id']][] = $r;
        }
        foreach ($episodes as $pages) {
            if (array_filter($pages, fn(array $p) => $p['source'] !== 'manual')) {
                continue; // only stories a person placed every page of
            }
            $first = $pages[0];
            $number = (int) $first['number'];
            $lengths[self::key($first['code'], $first['title'])][$number] = array_sum(array_map(fn(array $p) => $p['spread'] ? 2 : 1, $pages));
            $ocr[$number] ??= json_decode((string) @file_get_contents(sprintf('%s/ocr/%04d.json', $imprint->index, $number)), true)['pages'] ?? [];
            $top = [];
            foreach ($ocr[$number][$first['entry']] ?? [] as $w) {
                $word = Word::fromArray($w);
                $t = strtoupper(Features::norm($word->text));
                if ($word->y < 0.30 && $word->confidence >= 50 && strlen($t) >= 4 && !ctype_digit($t)) {
                    $top[$t] = true;
                }
            }
            $starts[$number][] = [$first['code'], array_keys($top)];
        }
        foreach (Db::all($pdo, "SELECT i.number, p.thumb FROM page p JOIN issue i ON i.id = p.issue_id
                JOIN imprint m ON m.id = i.imprint_id WHERE m.code = ? AND p.kind = 'scanner' AND p.source = 'manual'", [$imprint->code]) as $r) {
            $grey = self::grey($imprint->thumbPath((int) $r['number'], (string) $r['thumb']));
            if ($grey === null || self::spread($grey) < 12) { // a blank page says nothing about who scanned it
                continue;
            }
            if (!array_filter($tags, fn(array $t) => self::diff($t, $grey) < self::TAG_DIFF / 2)) {
                $tags[] = $grey;
            }
        }
        foreach (Db::all($pdo, "SELECT i.number, p.pos, p.thumb FROM page p JOIN issue i ON i.id = p.issue_id
                JOIN imprint m ON m.id = i.imprint_id WHERE m.code = ? AND p.kind IN ('ad', 'promo') AND p.source = 'manual'", [$imprint->code]) as $r) {
            $grey = self::grey($imprint->thumbPath((int) $r['number'], (string) $r['thumb']));
            if ($grey !== null && self::spread($grey) >= 12) { // a blank page looks like every other
                $ads[(int) $r['number']][] = [(int) $r['pos'], $grey];
            }
        }
        return new self($lengths, $starts, $tags, $ads);
    }

    /**
     * The expected length of each story with no page count, from its last checked episode in the few issues before.
     * Where the contents give a count it is better (3 Dec 2026, 6,314 checked episodes: exact for 79% against 67%).
     * @param list<Story> $stories
     * @return array<int, int> story index => pages
     */
    public function lengths(array $stories, int $number): array
    {
        $out = [];
        foreach ($stories as $k => $s) {
            $seen = $this->lengths[self::key($s->seriesCode(), $s->title)] ?? [];
            for ($n = $number - 1; $s->pages === null && $n >= $number - self::BACK; $n--) {
                if (isset($seen[$n])) {
                    $out[$k] = $seen[$n];
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Words a series' checked title pages show beyond its name: on at least 2 of its first pages (and a quarter of
     * them), and on the first pages of no more than one other series. This issue's own pages are left out, so a
     * checked issue isn't judged by what it taught.
     * @return array<string, list<string>> series code => words
     */
    public function titleWords(int $number): array
    {
        $starts = $seen = [];
        foreach ($this->starts as $n => $runs) {
            foreach ($n === $number ? [] : $runs as [$code, $words]) {
                $starts[$code] = ($starts[$code] ?? 0) + 1;
                foreach ($words as $w) {
                    $seen[$w][$code] = ($seen[$w][$code] ?? 0) + 1;
                }
            }
        }
        $out = [];
        foreach ($seen as $w => $codes) {
            foreach ($codes as $code => $k) {
                if ($k >= 2 && $k >= 0.25 * $starts[$code] && count($codes) <= 2 && !in_array(strtolower((string) $w), Features::STORY_STOP, true)) {
                    $out[$code][] = (string) $w;
                }
            }
        }
        return $out;
    }

    /** Does this thumbnail look like a scan group's credit page someone has marked? */
    public function isTag(string $thumb): bool
    {
        $grey = $this->tags ? self::grey($thumb) : null;
        return $grey !== null && (bool) array_filter($this->tags, fn(array $t) => self::diff($t, $grey) < self::TAG_DIFF);
    }

    /** @return array{0: int, 1: int}|null [issue, page] of a marked advert up to AD_WINDOW away this thumbnail matches */
    public function seenAd(int $number, string $thumb): ?array
    {
        $near = $this->adsNear($number);
        $grey = $near ? self::grey($thumb) : null;
        $best = null;
        foreach ($grey === null ? [] : $near as [$n, $pos, $ad]) {
            $d = self::diff($ad, $grey);
            if ($d < self::TAG_DIFF && ($best === null || $d < $best[0])) {
                $best = [$d, $n, $pos];
            }
        }
        return $best === null ? null : [$best[1], $best[2]];
    }

    /** What an issue's scan learned from the others, so the scanner scans it again when that changes. */
    public function signature(int $number): string
    {
        return implode(',', array_map(fn(array $a) => "$a[0]:$a[1]", $this->adsNear($number)));
    }

    /** @return list<array{0: int, 1: int, 2: list<int>}> [issue, page, grey] of the marked adverts near this issue */
    private function adsNear(int $number): array
    {
        $out = [];
        for ($n = $number - self::AD_WINDOW; $n <= $number + self::AD_WINDOW; $n++) {
            foreach ($n === $number ? [] : $this->ads[$n] ?? [] as [$pos, $grey]) {
                $out[] = [$n, $pos, $grey];
            }
        }
        return $out;
    }

    /** A thumbnail (or one half of a spread's: $part 0 or 1) as 24x32 grey, as the halves check compares them. */
    public static function grey(string $path, ?int $part = null): ?array
    {
        $img = @imagecreatefromjpeg($path);
        if ($img === false) {
            return null;
        }
        $w = imagesx($img);
        return self::greyOf($img, $part === null ? 0 : $part * intdiv($w, 2), 0, $part === null ? $w : intdiv($w, 2), imagesy($img), 24, 32);
    }

    /** A stretch of an image as grey values, $cols x $rows. @return list<int> row by row */
    public static function greyOf(\GdImage $img, int $x, int $y, int $w, int $h, int $cols, int $rows): array
    {
        $small = imagecreatetruecolor($cols, $rows);
        imagecopyresampled($small, $img, 0, 0, $x, $y, $cols, $rows, $w, $h);
        $out = [];
        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $v = imagecolorat($small, $c, $r);
                $out[] = (int) (0.299 * ($v >> 16 & 255) + 0.587 * ($v >> 8 & 255) + 0.114 * ($v & 255));
            }
        }
        return $out;
    }

    /** Mean difference of two grey images, 0-255. */
    public static function diff(array $a, array $b): float
    {
        return array_sum(array_map(fn(int $x, int $y) => abs($x - $y), $a, $b)) / count($a);
    }

    private static function spread(array $grey): float
    {
        $mean = array_sum($grey) / count($grey);
        return sqrt(array_sum(array_map(fn(int $v) => ($v - $mean) ** 2, $grey)) / count($grey));
    }

    private static function key(string $code, string $title): string
    {
        return $code . '|' . Features::norm($title === \ComicReader\Importer::UNTITLED ? '' : $title);
    }
}
