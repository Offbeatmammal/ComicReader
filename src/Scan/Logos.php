<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Contents\Story;

/**
 * A series prints its logo on the first page of each episode, but not always in the same place or at the same size.
 * So a story whose first page shows the logo of a story a person placed in a recent issue (Learned::logoRefs()) is
 * that series. Before the cut, each page that shows one is evidence that the story starts there, or on the page before
 * (Segmenter). After the cut:
 *  - an unknown story whose first page shows one series' logo takes that series and its newest story, with a minor
 *    flag, so one tap confirms it;
 *  - names read from the issue's own contents page need no check when every story's first page shows the logo of a
 *    checked story with the same series and title.
 * The matching is bin/logos.py (OpenCV SIFT features on the thumbnails). OpenCV is optional: without it, open()
 * gives null and the scanner skips this step. On one weekly anthology (821 checked story starts), 10 or more
 * features named 409 starts, 405 of them right, and 1 of 321 pages from inside a story.
 */
final class Logos
{
    public const int MIN = 10; // features that must agree, and twice as many as for any other series
    private const string SCRIPT = __DIR__ . '/../../bin/logos.py';

    private function __construct(private readonly string $python) {}

    /** null when Python or OpenCV is missing ('' turns it off) */
    public static function open(string $python): ?self
    {
        if ($python === '') {
            return null;
        }
        exec(escapeshellarg($python) . ' ' . escapeshellarg(self::SCRIPT) . ' --check 2>/dev/null', $out, $code);
        return $code === 0 ? new self($python) : null;
    }

    /** Does the pass act on an issue with these flags? */
    public static function wanted(array $flags): bool
    {
        return array_any($flags, fn(string $f) => str_starts_with($f, 'unknown story') || str_starts_with($f, 'story names read from'));
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: ?int, 4: string}> $refs Learned::logoRefs()
     * @param array<int, string> $thumbs page index => thumbnail path
     * @return array<int, string> page index => series code, for the pages that show one series' logo clearly
     */
    public function hits(array $refs, array $thumbs): array
    {
        $scores = $thumbs ? $this->inliers(array_column($refs, 4), array_values($thumbs)) : [];
        $out = [];
        foreach (count($scores) === count($thumbs) ? array_keys($thumbs) : [] as $k => $i) {
            if ($ref = self::best($refs, $scores[$k])) {
                $out[$i] = $ref[0];
            }
        }
        return $out;
    }

    /**
     * Name unknown stories and confirm list names from the logos (see the class comment). Changes $result's groups and
     * flags.
     * @param list<Story> $expected
     * @param list<array{0: string, 1: string, 2: string, 3: ?int, 4: string}> $refs Learned::logoRefs()
     * @param callable(int): string $thumb page index => thumbnail path
     * @return list<string> notes
     */
    public function apply(array &$result, array $expected, array $refs, callable $thumb): array
    {
        $firsts = [];
        foreach ($result['groups'] as $gi => $g) {
            if ($g['pages'] && !($g['panel'] ?? false)) {
                $firsts[$gi] = $g['pages'][0];
            }
        }
        $scores = $firsts ? $this->inliers(array_column($refs, 4), array_map($thumb, array_values($firsts))) : [];
        if (count($scores) !== count($firsts)) {
            return []; // the helper failed: as if there were no logos
        }
        [$named, $sure] = [[], true];
        foreach (array_keys($firsts) as $k => $gi) {
            $g = &$result['groups'][$gi];
            $ref = self::best($refs, $scores[$k]);
            if ($g['story'] === null) {
                [$a, $b] = [$g['pages'][0], end($g['pages'])];
                $at = array_search("unknown story at pages $a-$b", $result['flags'], true);
                if ($ref !== null && !isset($g['series']) && $at !== false) {
                    [$g['code'], $g['series'], $g['title'], $g['episode']] = $ref;
                    $result['flags'][$at] = "story names read from the logo at page $a";
                    $named[] = "{$ref[1]} at page $a";
                }
                $sure = false;
            } else {
                $s = $expected[$g['story']];
                $sure = $sure && $ref !== null && $ref[0] === $s->seriesCode() && Features::norm($ref[2]) === Features::norm($s->title);
            }
            unset($g);
        }
        $notes = $named ? ['named from logos: ' . implode(', ', $named)] : [];
        if ($sure && ($at = array_search(IssueList::FLAG, $result['flags'], true)) !== false) {
            unset($result['flags'][$at]);
            $result['flags'] = array_values($result['flags']);
            $notes[] = "names from the issue's own list match the logos of checked stories";
        }
        return $notes;
    }

    /**
     * The newest ref of the one series whose logo the page shows clearly, or null.
     * @param list<int> $scores features shared with each ref
     */
    private static function best(array $refs, array $scores): ?array
    {
        $by = [];
        foreach ($refs as $r => $ref) {
            $by[$ref[0]] = max($by[$ref[0]] ?? 0, (int) ($scores[$r] ?? 0));
        }
        arsort($by);
        [$top, $next] = [array_values($by)[0] ?? 0, array_values($by)[1] ?? 0];
        if ($top < self::MIN || $next * 2 > $top) {
            return null;
        }
        $code = (string) array_key_first($by); // a numeric code becomes an int key
        return array_find($refs, fn(array $ref) => $ref[0] === $code); // refs are newest first
    }

    /**
     * @param list<string> $refs @param list<string> $pages thumbnail paths
     * @return list<list<int>> for each page, the features it shares with each ref; [] if the helper fails
     */
    private function inliers(array $refs, array $pages): array
    {
        $p = proc_open([$this->python, self::SCRIPT], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($p)) {
            return [];
        }
        fwrite($pipes[0], json_encode(['refs' => $refs, 'pages' => $pages]));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $r = proc_close($p) === 0 ? json_decode((string) $out, true) : null;
        return is_array($r) ? $r : [];
    }
}
