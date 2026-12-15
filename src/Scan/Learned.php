<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Contents\Story;
use ComicReader\Db;
use ComicReader\Imprint;
use ComicReader\Numbering;

/**
 * What people have fixed by hand on the site teaches the scanner about the issues still to come:
 *  - how long each story's last checked episode was, for a story whose contents give no page count;
 *  - what a scan group's credit page looks like, so the same page in a new issue is a scanner page whatever its file
 *    is called;
 *  - what the adverts people marked look like: a house ad runs for weeks, so the same page in an issue up to
 *    AD_WINDOW away is an advert too (and a checked issue that kept it in a story gets a second look, Importer);
 *  - each checked story's first page, whose logo names the same series in the next LOGO_BACK issues (Logos).
 * "Checked" means set by hand: pages with source 'manual' (editing or verifying an issue sets them). Windows count
 * the imprint's issues in reading order, so a gap in the library doesn't shrink them.
 */
final class Learned
{
    private const int BACK = 4;          // issues back to look for a story's last episode
    private const float TAG_DIFF = 8.0;  // of 255 at 24x32 grey: a credit page repeats within 0-2, other pages 19+
    /** Issues either side whose marked adverts a page is compared with: a house ad runs for weeks. */
    public const int AD_WINDOW = 8;
    private const int LOGO_BACK = 8; // issues back whose checked story starts Logos compares
    private const int LOGO_REFS = 3; // the newest starts kept for each series

    /** @var array<int, int>|null issue number => its place in $numbers */
    private ?array $at = null;

    /**
     * @param array<string, array<int, int>> $lengths "code|title" => issue number => pages
     * @param list<list<int>> $tags credit pages people marked, as 24x32 grey
     * @param array<int, list<array{0: int, 1: list<int>}>> $ads issue number => [page, 24x32 grey] of marked adverts
     * @param list<int> $numbers the imprint's issue numbers in reading order
     * @param array<int, list<array{0: string, 1: string, 2: string, 3: ?int, 4: string}>> $starts issue number =>
     *     [code, series, title, episode, thumbnail path] of the first page of each checked story
     */
    public function __construct(
        private readonly array $lengths = [],
        private readonly array $tags = [],
        private readonly array $ads = [],
        private readonly array $numbers = [],
        private readonly array $starts = [],
    ) {}

    /** Everything checked on the site for one imprint. */
    public static function fromDb(\PDO $pdo, Imprint $imprint): self
    {
        $lengths = $tags = $ads = $starts = [];
        $rows = Db::all($pdo, "SELECT i.number, s.code, s.name, a.title, e.number AS episode, p.spread, p.source, p.thumb, ep.episode_id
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
            $lengths[self::key($first['code'], $first['title'])][(int) $first['number']] = array_sum(array_map(fn(array $p) => $p['spread'] ? 2 : 1, $pages));
            $starts[(int) $first['number']][] = [(string) $first['code'], (string) $first['name'],
                $first['title'] === \ComicReader\Importer::UNTITLED ? '' : (string) $first['title'],
                $first['episode'] === null ? null : (int) $first['episode'], $imprint->thumbPath((int) $first['number'], (string) $first['thumb'])];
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
        $numbers = array_map('intval', array_column(Db::all($pdo, 'SELECT i.number FROM issue i JOIN imprint m ON m.id = i.imprint_id
            WHERE m.code = ? ORDER BY i.seq', [$imprint->code]), 'number'));
        return new self($lengths, $tags, $ads, $numbers, $starts);
    }

    /**
     * The expected length of each story with no page count, from its last checked episode in the few issues before.
     * A page count from the contents is better, so it is only a fallback.
     * @param list<Story> $stories
     * @return array<int, int> story index => pages
     */
    public function lengths(array $stories, int $number): array
    {
        $out = [];
        foreach ($stories as $k => $s) {
            $seen = $this->lengths[self::key($s->seriesCode(), $s->title)] ?? [];
            foreach ($s->pages === null ? array_reverse($this->near($number, self::BACK, 0)) : [] as $n) {
                if (isset($seen[$n])) {
                    $out[$k] = $seen[$n];
                    break;
                }
            }
        }
        return $out;
    }

    /** Does a thumbnail (as 24x32 grey) look like a scan group's credit page someone has marked? */
    public function isTag(array $grey): bool
    {
        return (bool) array_filter($this->tags, fn(array $t) => self::diff($t, $grey) < self::TAG_DIFF);
    }

    /** @return array{0: int, 1: int}|null [issue, page] of a marked advert up to AD_WINDOW away a thumbnail (24x32 grey) matches */
    public function seenAd(int $number, array $grey): ?array
    {
        $best = null;
        foreach ($this->adsNear($number) as [$n, $pos, $ad]) {
            $d = self::diff($ad, $grey);
            if ($d < self::TAG_DIFF && ($best === null || $d < $best[0])) {
                $best = [$d, $n, $pos];
            }
        }
        return $best === null ? null : [$best[1], $best[2]];
    }

    /**
     * What an issue's scan learned from the others, so the scanner scans it again when that changes: the adverts
     * marked nearby and, where Logos acted ($logos), the story starts it compared.
     */
    public function signature(int $number, bool $logos = false): string
    {
        $sig = implode(',', array_map(fn(array $a) => "$a[0]:$a[1]", $this->adsNear($number)));
        return $logos && ($refs = $this->logoRefs($number)) ? $sig . '|logos:' . substr(sha1(json_encode($refs)), 0, 10) : $sig;
    }

    /**
     * The checked story starts of the LOGO_BACK issues before this one, newest first, at most LOGO_REFS a series,
     * each episode moved on by the issues since.
     * @return list<array{0: string, 1: string, 2: string, 3: ?int, 4: string}> [code, series, title, episode, thumbnail]
     */
    public function logoRefs(int $number): array
    {
        [$out, $per] = [[], []];
        foreach ($this->starts ? array_reverse($this->near($number, self::LOGO_BACK, 0)) : [] as $k => $n) {
            foreach ($this->starts[$n] ?? [] as [$code, $series, $title, $episode, $thumb]) {
                if (($per[$code] = ($per[$code] ?? 0) + 1) <= self::LOGO_REFS) {
                    $out[] = [$code, $series, $title, $episode === null ? null : $episode + $k + 1, $thumb];
                }
            }
        }
        return $out;
    }

    /** @return list<array{0: int, 1: int, 2: list<int>}> [issue, page, grey] of the marked adverts near this issue */
    private function adsNear(int $number): array
    {
        $out = [];
        foreach ($this->ads ? $this->near($number, self::AD_WINDOW, self::AD_WINDOW) : [] as $n) {
            foreach ($this->ads[$n] ?? [] as [$pos, $grey]) {
                $out[] = [$n, $pos, $grey];
            }
        }
        return $out;
    }

    /** @return list<int> up to $before issues before $number in reading order and $after after it, in order */
    private function near(int $number, int $before, int $after): array
    {
        $this->at ??= array_flip($this->numbers);
        [$order, $at] = [$this->numbers, $this->at[$number] ?? null];
        if ($at === null) { // an issue not imported yet: placed by its number
            $order[] = $number;
            usort($order, fn(int $a, int $b) => Numbering::seq($a) <=> Numbering::seq($b));
            $at = (int) array_search($number, $order, true);
        }
        return [...array_slice($order, max(0, $at - $before), min($at, $before)), ...array_slice($order, $at + 1, $after)];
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
