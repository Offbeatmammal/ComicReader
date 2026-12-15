<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Contents\Story;

/**
 * An issue's own contents page ("IN THIS ISSUE"), read when no contents source knows the issue. It is easier to read
 * than the stories' title pages, so it names the stories the segmenter then looks for.
 *
 * Two layouts are read:
 *  - one heading per story, "SERIES // TITLE": read outwards from the "//" along its line, in capitals only (a
 *    two-column page's sentence-case text on the other side stops it). An unknown series is kept as printed.
 *  - a series name over each blurb, with no title: a line of capitals that is a series the library already has,
 *    exactly or with a letter or two misread. Unknown capitals are left out ("COVER ART" is no story).
 *
 * The page is found by its heading, in capitals, in the first few pages. The imprint's 'list_headings' (config.php) add headings
 * to look for, for a title whose contents page says something else ("ALSO IN THIS ISSUE", "THIS WEEK").
 */
final class IssueList
{
    public const array HEADINGS = ['IN THIS ISSUE', 'CONTENTS'];
    public const string FLAG = "story names read from the issue's own list";
    public const int LOOK = 6;              // pages from the front to look at
    private const float LINE = 0.008;        // same line: this close in page height
    private const float GAP = 0.12;          // a gap this wide along a line is the next column

    /**
     * @param list<Page>   $pages    the issue's pages, in order
     * @param list<string> $headings headings that mark the contents page (letters only are compared, so spaced-out
     *                               lettering "I N T H I S I S S U E" still matches)
     * @param list<string> $known    series names the library has, to spell names the way they are already spelt
     * @param array<string, string> $aliases a name as the page prints it (norm()) => the series it is (learn())
     * @return list<Story> the stories in printed order; [] if no contents page was found
     */
    public static function read(array $pages, array $headings, array $known, array $aliases = []): array
    {
        $names = [];
        foreach ($known as $name) {
            $names[self::norm($name)] ??= $name;
        }
        unset($names['']);
        foreach ($aliases as $printed => $name) { // learned: "PATROL" is Star Patrol Adventures here
            $names[$printed] ??= $name;
        }
        foreach (array_slice($pages, 0, self::LOOK) as $page) {
            // headings are lettered in capitals: "the contents of" in a reader's letter is not one
            if (!self::isContentsPage($page, $headings)) {
                continue;
            }
            $stories = self::headed($page->words, $names) ?: self::named($page->words, $names);
            if ($stories) {
                return $stories;
            }
        }
        return [];
    }

    /** Is this the issue's contents page: one of the headings, in capitals? */
    public static function isContentsPage(Page $page, array $headings): bool
    {
        $keys = array_filter(array_map(self::letters(...), $headings));
        $caps = array_filter($page->words, fn(Word $w) => $w->text === mb_strtoupper($w->text));
        $text = self::letters(implode(' ', array_map(fn(Word $w) => $w->text, $caps)));
        if ($text !== '' && array_filter($keys, fn(string $k) => str_contains($text, $k))) {
            return true;
        }
        // the heading is often lost to the art behind it: two "SERIES // TITLE" headings and a "created by" line are
        // the page as surely
        return count(array_filter($page->words, fn(Word $w) => $w->text === '//')) >= 2
            && str_contains(implode(' ', array_map(fn(Word $w) => $w->text, $page->words)), ' created by ');
    }

    /**
     * What this title's contents page calls each series, from an issue that has both the page and a contents source:
     * a name on the page that matched none of the issue's expected series is paired with the one expected series
     * nothing on the page matched, when the two share a word or read alike ("PATROL" -> Star Patrol Adventures, "JUNGLE
     * GRL" -> Jungle Girl). A pairing is only trusted once two issues agree (aliases()).
     * @param list<Page>  $pages
     * @param list<Story> $stories the issue's expected stories
     * @return list<array{0: string, 1: string}> [the name as printed (norm()), the series]
     */
    public static function learn(array $pages, array $headings, array $stories): array
    {
        $listed = self::read($pages, $headings, array_map(fn(Story $s) => $s->series, $stories));
        $expected = array_unique(array_map(fn(Story $s) => $s->series, $stories));
        $matched = array_map(fn(Story $s) => $s->series, $listed);
        $free = array_values(array_diff($expected, $matched));
        $words = fn(string $s) => array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower($s)) ?: [], fn(string $w) => strlen($w) >= 3);
        $pairs = [];
        foreach (array_diff($matched, $expected) as $printed) {
            $near = array_values(array_filter($free, function (string $series) use ($printed, $words): bool {
                similar_text(self::norm($printed), self::norm($series), $pct);
                return array_intersect($words($printed), $words($series)) || $pct >= 70;
            }));
            if (count($near) === 1) {
                $pairs[] = [self::norm($printed), $near[0]];
            }
        }
        return $pairs;
    }

    /**
     * The pairings two or more issues agree on (the most-seen one for each printed name).
     * @param array<string, list<array{0: string, 1: string}>> $byIssue learn()'s pairs per issue
     * @return array<string, string>
     */
    public static function aliases(array $byIssue): array
    {
        $seen = [];
        foreach ($byIssue as $pairs) {
            foreach ($pairs as [$printed, $series]) {
                $seen[$printed][$series] = ($seen[$printed][$series] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($seen as $printed => $counts) {
            arsort($counts);
            if (reset($counts) >= 2) {
                $out[(string) $printed] = (string) array_key_first($counts);
            }
        }
        return $out;
    }

    /** "SERIES // TITLE" lines. @param array<string, string> $names */
    private static function headed(array $words, array $names): array
    {
        $out = [];
        foreach ($words as $slash) {
            if ($slash->text !== '//') {
                continue;
            }
            $line = array_filter($words, fn(Word $w) => $w !== $slash && abs($w->y - $slash->y) < self::LINE);
            usort($line, fn(Word $a, Word $b) => $a->x <=> $b->x);
            $left = array_reverse(array_values(array_filter($line, fn(Word $w) => $w->x < $slash->x)));
            $right = array_values(array_filter($line, fn(Word $w) => $w->x > $slash->x));
            $series = array_reverse(self::caps($left));
            $title = self::caps($right);
            if (!$series || preg_match('/WWW|HTTP|\.COM|\.CO\b/', implode(' ', [...$series, ...$title]))) {
                continue; // a web address
            }
            $name = null;
            for ($k = 0; $k < count($series) && $name === null; $k++) { // drop stray words in front: "PLANET 7 STAR PATROL"
                $name = self::like(self::norm(implode(' ', array_slice($series, $k))), $names, true);
            }
            if ($name === null) {
                while (count($series) > 1 && (ctype_digit($series[0]) || strlen($series[0]) <= 2)) { // the other column's tail
                    array_shift($series);
                }
                $name = self::titleCase($series);
            }
            $title = self::titleCase($title);
            // "Part Five" is an episode, not a story title
            $out[] = new Story($name, preg_match('/^(part|chapter|episode)\W+\w+$/i', $title) ? '' : $title);
        }
        return $out;
    }

    /** Series names on lines of their own, known ones only. @param array<string, string> $names */
    private static function named(array $words, array $names): array
    {
        $rows = [];
        foreach ($words as $w) {
            if ($w->confidence >= 80 && preg_match("/^[A-Z][A-Z'\x{2019}\-!?]+$/u", $w->text)) {
                $rows[(int) round($w->y / 0.012)][] = $w;
            }
        }
        ksort($rows);
        $out = [];
        foreach ($rows as $row) {
            usort($row, fn(Word $a, Word $b) => $a->x <=> $b->x);
            $runs = [[]];
            foreach ($row as $i => $w) {
                if ($i && $w->x - $row[$i - 1]->x > self::GAP) {
                    $runs[] = [];
                }
                $runs[array_key_last($runs)][] = $w->text;
            }
            foreach ($runs as $run) {
                $key = self::norm(implode(' ', $run));
                $name = strlen($key) >= 4 ? self::like($key, $names, false) : null;
                if ($name !== null && !isset($out[self::norm($name)])) {
                    $out[self::norm($name)] = new Story($name);
                }
            }
        }
        return array_values($out);
    }

    /** The known name this is: exact, the one name ending in it ("FOE" -> Feral & Foe), or a letter or two off. */
    private static function like(string $key, array $names, bool $endings): ?string
    {
        if ($key === '') {
            return null;
        }
        if (isset($names[$key])) {
            return $names[$key];
        }
        if ($endings && strlen($key) >= 3) {
            $ends = array_filter($names, fn(string $n, string $k) => $k !== $key && str_ends_with($k, $key), ARRAY_FILTER_USE_BOTH);
            if (count($ends) === 1) {
                return reset($ends);
            }
        }
        if (strlen($key) >= 8) {
            $best = null;
            foreach ($names as $k => $n) {
                similar_text($key, (string) $k, $pct);
                if ($pct >= 85 && ($best === null || $pct > $best[0])) {
                    $best = [$pct, $n];
                }
            }
            return $best[1] ?? null;
        }
        return null;
    }

    /** @param list<Word> $words @return list<string> the capitals at the start, up to the first other word */
    private static function caps(array $words): array
    {
        $out = [];
        foreach ($words as $w) {
            if (!preg_match("/^[A-Z0-9][A-Z0-9'\x{2019}&\-!?.,:]*$/u", $w->text)) {
                break;
            }
            $out[] = $w->text;
        }
        return $out;
    }

    /** ['THE', 'LOST', 'MOON'] -> "The Lost Moon"; G.I. stays in capitals. */
    public static function titleCase(array $words): string
    {
        $small = ['a', 'an', 'and', 'at', 'for', 'in', 'of', 'on', 'or', 'the', 'to'];
        $out = [];
        foreach ($words as $k => $w) {
            $w = mb_strtolower(str_replace("\u{2019}", "'", $w));
            $out[] = match (true) {
                (bool) preg_match('/^(?:[a-z]\.)+[a-z]?$/', $w) => mb_strtoupper($w),
                $k > 0 && in_array($w, $small, true) => $w,
                default => implode('-', array_map(fn(string $x) => mb_strtoupper(mb_substr($x, 0, 1)) . mb_substr($x, 1), explode('-', $w))),
            };
        }
        return implode(' ', $out);
    }

    private static function norm(string $s): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($s));
    }

    private static function letters(string $s): string
    {
        return (string) preg_replace('/[^A-Z]/', '', mb_strtoupper($s));
    }
}
