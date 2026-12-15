<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;

/**
 * Better copies of pages from other editions (page_alt): a story of the same series and title in another imprint
 * (a collected edition reprinting a story from the issues) is matched page by page on thumbnails, and where the two pages are
 * plainly the same and the other copy is bigger, the reader shows that one instead (unless asked for originals).
 * Only sure matches count: each page the other's closest, clearly closer than any other page, and in reading order.
 */
final class AltPages
{
    /** Mean grey difference (0-255, 24x32 thumbnails, equalised) above which two pages are not the same page. */
    public const float MAX_DIFF = 62.0;
    /** How much closer the match must be than the next closest page of the story. */
    public const float MIN_MARGIN = 4.0;
    /** The other copy must have this many times the pixels to be worth showing instead. */
    public const float MIN_GAIN = 1.15;

    /** @var array<int, ?string> page id => grey thumbnail, one byte a pixel (pack('C*')) */
    private array $grey = [];
    /** @var array<int, list<array<string, mixed>>> arc id => its pages (pages()) */
    private array $arcPages = [];
    /** @var array<int, array{0: bool, 1: bool}> page id => [in colour (not black on yellowed paper), greyscale] */
    private array $colour = [];

    /** @param list<string> $reprints codes of the imprints that reprint other imprints' stories (config 'reprints') */
    public function __construct(private PDO $pdo, private Images $images, private array $reprints) {}

    /** Rebuild page_alt from scratch. @return int pages given a better copy */
    public function rebuild(): int
    {
        $pairs = !$this->reprints ? [] : Db::all($this->pdo, "SELECT a.id AS a, b.id AS b FROM arc a
            JOIN series sa ON sa.id = a.series_id JOIN imprint ma ON ma.id = sa.imprint_id
            JOIN series sb ON lower(sb.name) = lower(sa.name) AND sb.imprint_id <> sa.imprint_id
            JOIN imprint mb ON mb.id = sb.imprint_id
            JOIN arc b ON b.series_id = sb.id AND lower(b.title) = lower(a.title)
            WHERE a.title <> ? AND mb.code IN (SELECT value FROM json_each(?)) AND ma.code NOT IN (SELECT value FROM json_each(?))",
            [Importer::UNTITLED, json_encode($this->reprints), json_encode($this->reprints)]);
        $alt = [];
        $area = fn(array $r) => (int) $r['w'] * (int) $r['h'];
        $median = function (array $v): float {
            sort($v);
            return (float) $v[intdiv(count($v), 2)];
        };
        foreach ($pairs as $pair) {
            [$pa, $pb] = [$this->pages((int) $pair['a']), $this->pages((int) $pair['b'])];
            if (!$pa || !$pb) {
                continue;
            }
            [$ga, $gb] = [array_map($this->greyOf(...), $pa), array_map($this->greyOf(...), $pb)];
            $d = [];
            foreach ($ga as $x => $p) {
                foreach ($gb as $y => $q) {
                    $d[$x][$y] = self::diff($p, $q);
                }
            }
            $picked = self::pick($d);
            // the reprint stands in only where its pages are bigger, story by story (not page by page: a newsprint
            // page scanned large is still newsprint)
            if (!$picked || $median(array_map(fn($m) => $area($pb[$m[1]]), $picked))
                    < self::MIN_GAIN * $median(array_map(fn($m) => $area($pa[$m[0]]), $picked))) {
                continue;
            }
            foreach ($picked as [$x, $y]) {
                if (($this->colour[(int) $pa[$x]['id']][0] ?? false) && ($this->colour[(int) $pb[$y]['id']][1] ?? false)) {
                    continue; // a colour page reprinted in black and white: the original is better
                }
                $alt[(int) $pa[$x]['id']] = [(int) $pb[$y]['id'], $d[$x][$y]];
            }
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM page_alt');
            $ins = $this->pdo->prepare('INSERT INTO page_alt (page_id, alt_id, score) VALUES (?, ?, ?)');
            foreach ($alt as $id => [$altId, $score]) {
                $ins->execute([$id, $altId, round($score, 1)]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return count($alt);
    }

    /**
     * The sure matches in a difference table d[x][y] (x: one story's pages in reading order, y: the other's):
     * each the other's closest, MIN_MARGIN closer than the next, under MAX_DIFF, then the longest run that keeps
     * both reading orders (a stray match out of order is dropped).
     * @param array<int, array<int, float>> $d
     * @return list<array{0: int, 1: int}>
     */
    public static function pick(array $d): array
    {
        $best = []; // y => [x, diff]
        foreach ($d as $x => $row) {
            foreach ($row as $y => $v) {
                if (!isset($best[$y]) || $v < $best[$y][1]) {
                    $best[$y] = [$x, $v];
                }
            }
        }
        $sure = [];
        foreach ($d as $x => $row) {
            asort($row);
            $ys = array_keys($row);
            $y = $ys[0];
            $margin = isset($ys[1]) ? $row[$ys[1]] - $row[$y] : INF;
            if ($row[$y] <= self::MAX_DIFF && $margin >= self::MIN_MARGIN && $best[$y][0] === $x) {
                $sure[] = [$x, $y];
            }
        }
        // longest increasing run of y along x (sure is in x order already)
        $len = $prev = [];
        foreach ($sure as $k => [, $y]) {
            [$len[$k], $prev[$k]] = [1, null];
            for ($j = 0; $j < $k; $j++) {
                if ($sure[$j][1] < $y && $len[$j] + 1 > $len[$k]) {
                    [$len[$k], $prev[$k]] = [$len[$j] + 1, $j];
                }
            }
        }
        if (!$sure) {
            return [];
        }
        $out = [];
        for ($k = array_keys($len, max($len))[0]; $k !== null; $k = $prev[$k]) {
            $out[] = $sure[$k];
        }
        return array_reverse($out);
    }

    /** Mean absolute difference of two grey thumbnails; a missing thumbnail never matches. */
    private static function diff(?array $a, ?array $b): float
    {
        if ($a === null || $b === null) {
            return INF;
        }
        $sum = 0;
        foreach ($a as $k => $v) {
            $sum += abs($v - $b[$k]);
        }
        return $sum / count($a);
    }

    /** @return list<array<string, mixed>> a story's single story pages in reading order, as Library::page() gives them */
    private function pages(int $arcId): array
    {
        return $this->arcPages[$arcId] ??= Db::all($this->pdo, "SELECT p.*, i.number, i.imprint_id, i.file, i.size AS issue_size, i.mtime AS issue_mtime,
                m.code AS imprint_code
            FROM episode e JOIN episode_page ep ON ep.episode_id = e.id JOIN page p ON p.id = ep.page_id
            JOIN issue i ON i.id = e.issue_id JOIN imprint m ON m.id = i.imprint_id
            WHERE e.arc_id = ? AND p.hidden = 0 AND p.missing = 0 AND p.spread = 0 AND i.missing = 0
            ORDER BY i.seq, e.number, p.at", [$arcId]);
    }

    /** The page's thumbnail as 24x32 grey levels, histogram-equalised (a yellowed newsprint scan and a clean
     * reprint then compare on shapes, not paper). @return ?list<int> */
    private function greyOf(array $page): ?array
    {
        $id = (int) $page['id'];
        if (!array_key_exists($id, $this->grey)) {
            $this->grey[$id] = $this->equalised($page);
        }
        return $this->grey[$id] === null ? null : array_values(unpack('C*', $this->grey[$id]));
    }

    /** greyOf() worked out, packed one byte a pixel. */
    private function equalised(array $page): ?string
    {
        $id = (int) $page['id'];
        try {
            $src = @imagecreatefromstring((string) file_get_contents($this->images->thumbFile($page)));
        } catch (\Throwable) {
            $src = false;
        }
        if ($src !== false) {
            imagepalettetotruecolor($src);
        }
        $small = $src === false ? false : imagescale($src, 24, 32, IMG_BILINEAR_FIXED);
        if ($small === false) {
            return null;
        }
        $v = [];
        $vivid = $chroma = 0;
        for ($y = 0; $y < 32; $y++) {
            for ($x = 0; $x < 24; $x++) {
                $c = imagecolorat($small, $x, $y);
                [$r, $g, $b] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
                $v[] = (int) round(0.299 * $r + 0.587 * $g + 0.114 * $b);
                $chroma += $k = max($r, $g, $b) - min($r, $g, $b);
                $vivid += $k > 60 ? 1 : 0; // paper tint stays well under 60
            }
        }
        $this->colour[$id] = [$vivid > 0.1 * count($v), $chroma < 10 * count($v)]; // muted colour reprints average well over 10
        $sorted = $v;
        sort($sorted);
        $rank = array_flip(array_reverse($sorted, true)); // grey level => its first position in sorted order
        $n = count($v) - 1;
        return pack('C*', ...array_map(fn(int $g) => intdiv($rank[$g] * 255, $n), $v));
    }
}
