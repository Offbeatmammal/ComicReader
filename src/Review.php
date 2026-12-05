<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;

/**
 * The review queue: issues the scanner flagged (status 'review') and nobody has verified yet,
 * grouped by what their flags say and ordered worst first, so the many near-certain ones can be cleared in bulk
 * and the real problems looked at one by one.
 */
final readonly class Review
{
    /** Flag kind => [label, severity]. The flag texts come from Scan\Segmenter and Scan\Scanner. */
    public const array KINDS = [
        'missing' => ['Expected story not found', 3.0],
        'unknown' => ['Unexpected story', 2.0],
        'count' => ['Page count off', 2.0],
        'unreadable' => ['Unreadable page', 2.0],
        'kept' => ['Looks non-story but kept', 1.0],
        'dropped' => ['Page left out', 1.0],
        'nocontents' => ['No contents list', 1.0],
        'listed' => ['Story names read from the issue’s own list', 0.3],
        'model' => ['Pages set from a closer look', 0.3],
        'weak' => ['Unclear story boundaries', 0.5],
        'taken' => ['Page taken back into a story', 1.0],
        'read' => ['A closer look at the page disagrees', 1.0],
        'second' => ['Second look at a checked issue', 1.5],
        'other' => ['Other', 1.0],
    ];

    /** Filter groups for the queue: key => [label, predicate over the issue's flag kinds]. */
    public const array GROUPS = [
        'all' => 'Everything',
        'weak' => 'Only unclear story boundaries',
        'minor' => 'Only unclear boundaries, left-out pages, names or pages to confirm',
        'missing' => 'An expected story not found',
        'unknown' => 'An unexpected story',
        'count' => 'Page count off',
    ];

    public const array SORTS = ['worst' => 'Worst first', 'number' => 'By number'];

    public function __construct(private PDO $pdo) {}

    /**
     * A scanner flag in plain words: page numbers from 1 as everywhere else on the site (the scanner counts from 0),
     * series codes as names, "3p" as "3 pages". kindOf() still reads the raw flag.
     * @param array<string, string> $names series code => name
     */
    public static function describe(string $flag, array $names = []): string
    {
        $flag = preg_replace_callback('/\bpages? (\d+)(?:-(\d+))?/', fn(array $m) => isset($m[2]) && $m[2] !== $m[1]
            ? 'pages ' . ($m[1] + 1) . '–' . ($m[2] + 1) : 'page ' . ($m[1] + 1), $flag);
        $flag = preg_replace_callback('/\b(\d+)p\b/', fn(array $m) => $m[1] . ($m[1] === '1' ? ' page' : ' pages'), $flag);
        $flag = str_replace(
            ['expected ~', "story names read from the issue's own list", 'no contents list', 'dropped without evidence', 'unknown story at', 'looks like non-story but kept', 'weak boundaries at'],
            ['expected about ', 'story names read from the issue’s own contents page: check them', 'no contents list for this issue', 'left out', 'unexpected story at', 'kept, though it looks like non-story',
                'unclear story boundaries at'],
            $flag);
        return preg_replace_callback('/\b[A-Z][A-Z0-9]{2,}\b/', fn(array $m) => $names[$m[0]] ?? $m[0], $flag);
    }

    /**
     * Has an editor (or a correction) dealt with this flag? A verified issue has dealt with all of them. Otherwise a
     * flag is dealt with once every page it names (or every page of the story it names) has been set by hand or
     * hidden (the scanner's own guesses don't count). "Missing", "no contents list", "unreadable" and
     * "second look" (pages a person set, which something learned since disagrees with) need Verify. Flag positions are 0-based page pos, like the scanner's.
     */
    public static function flagDone(string $flag, array $pages, string $status): bool
    {
        if ($status === 'verified') {
            return true;
        }
        $byPos = array_column($pages, null, 'pos');
        $set = fn(array $p): bool => $p['source'] === 'manual' || (bool) $p['hidden'];
        if (preg_match('/^(\S+) has \d+p, expected/', $flag, $m)) {
            $of = array_filter($pages, fn(array $p) => $p['series_code'] === $m[1]);
            return $of === [] || count(array_filter($of, $set)) === count($of);
        }
        if (self::kindOf($flag) === 'listed') { // settled once every story page is set by hand
            $story = array_filter($pages, fn(array $p) => ($p['kind'] ?? null) === 'story');
            return count(array_filter($story, $set)) === count($story);
        }
        if (in_array(self::kindOf($flag), ['missing', 'unreadable', 'second'], true) || !preg_match('/\bpages? (\d+)(?:-(\d+))?/', $flag, $m)) {
            return false;
        }
        foreach (range((int) $m[1], (int) ($m[2] ?? $m[1])) as $pos) {
            $p = $byPos[$pos] ?? null;
            if ($p !== null && !$set($p)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The pages a flag is about, for Check pages' "Tick" link: the pages it names, or the pages of the series it
     * counts ("JD has 8p"). [] for flags about the whole issue. @return list<int> page pos, 0-based
     */
    public static function flagPages(string $flag, array $pages): array
    {
        if (preg_match('/^(\S+) has \d+p, expected/', $flag, $m)) {
            return array_values(array_map(fn(array $p) => (int) $p['pos'],
                array_filter($pages, fn(array $p) => $p['series_code'] === $m[1] && !$p['hidden'])));
        }
        if (in_array(self::kindOf($flag), ['missing', 'unreadable', 'nobarney', 'listed'], true) || !preg_match('/\bpages? (\d+)(?:-(\d+))?/', $flag, $m)) {
            return [];
        }
        return range((int) $m[1], (int) ($m[2] ?? $m[1]));
    }

    /** An issue's status as editors see it: one word everywhere ("to check" for the scanner's "review"). */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'review' => 'to check',
            'auto' => 'automatic',
            default => $status, // verified
        };
    }

    public static function kindOf(string $flag): string
    {
        return match (true) {
            str_starts_with($flag, 'missing ') => 'missing',
            str_starts_with($flag, 'unknown story') => 'unknown',
            (bool) preg_match('/ has \d+p, expected/', $flag) => 'count',
            str_contains($flag, ' unreadable') => 'unreadable',
            str_ends_with($flag, 'looks like non-story but kept') => 'kept',
            str_ends_with($flag, 'dropped without evidence') => 'dropped',
            $flag === 'no contents list' => 'nocontents',
            str_starts_with($flag, 'story names read from') => 'listed',
            str_starts_with($flag, 'weak boundaries') => 'weak',
            str_contains($flag, ' taken back into ') => 'taken',
            str_starts_with($flag, 'second look:') => 'second',
            (bool) preg_match('/^page \d+ read as /', $flag) => 'read',
            (bool) preg_match('/^page \d+ set from the model/', $flag) => 'model',
            default => 'other',
        };
    }

    public static function inGroup(string $group, array $kinds): bool
    {
        $only = fn(array $allowed) => !array_diff($kinds, $allowed);
        return match ($group) {
            'weak' => $only(['weak']),
            'minor' => $only(['weak', 'dropped', 'listed', 'model']),
            'missing', 'unknown', 'count' => in_array($group, $kinds, true),
            default => true,
        };
    }

    /**
     * Every issue awaiting review that the account may see, with its flag kinds and severity, in queue order.
     * @param list<int>|null $imprintIds null = all
     * @return list<array{id: int, number: int, imprint_id: int, status: string, flags: list<string>, kinds: list<string>, severity: float}>
     */
    public function queue(?array $imprintIds, string $group = 'all', string $sort = 'worst'): array
    {
        $rows = [];
        foreach (Db::all($this->pdo, "SELECT id, number, imprint_id, status, flags FROM issue
                WHERE status = 'review' AND missing = 0") as $r) {
            if ($imprintIds !== null && !in_array((int) $r['imprint_id'], $imprintIds, true)) {
                continue;
            }
            $flags = json_decode($r['flags'], true) ?: [];
            $kinds = array_values(array_unique(array_map(self::kindOf(...), $flags)));
            if (!self::inGroup($group, $kinds)) {
                continue;
            }
            $severity = array_sum(array_map(fn(string $f) => self::KINDS[self::kindOf($f)][1], $flags));
            $rows[] = ['id' => (int) $r['id'], 'number' => (int) $r['number'], 'imprint_id' => (int) $r['imprint_id'],
                'status' => $r['status'], 'flags' => $flags, 'kinds' => $kinds, 'severity' => $severity];
        }
        usort($rows, $sort === 'number'
            ? fn(array $a, array $b) => [$a['imprint_id'], $a['number']] <=> [$b['imprint_id'], $b['number']]
            : fn(array $a, array $b) => [$b['severity'], $a['number']] <=> [$a['severity'], $b['number']]);
        return $rows;
    }

    /** How many issues fall in each group. @return array<string, int> */
    public function groupCounts(?array $imprintIds): array
    {
        $all = $this->queue($imprintIds);
        $counts = [];
        foreach (array_keys(self::GROUPS) as $g) {
            $counts[$g] = count(array_filter($all, fn(array $r) => self::inGroup($g, $r['kinds'])));
        }
        return $counts;
    }

    /** The issue after $issueId in this queue (or the first one when it is not in it any more). */
    public function next(?array $imprintIds, string $group, string $sort, int $issueId): ?int
    {
        $ids = array_column($this->queue($imprintIds, $group, $sort), 'id');
        $at = array_search($issueId, $ids, true);
        $rest = $at === false ? $ids : array_slice($ids, $at + 1);
        return $rest[0] ?? null;
    }

    /**
     * Pages of several issues in scan order, as story-coloured segments for the queue's page bars.
     * @param list<int> $issueIds
     * @return array<int, list<array{c: ?int, hidden: int, spread: int}>> issue id => segments; c = colour index
     */
    public function bars(array $issueIds): array
    {
        if (!$issueIds) {
            return [];
        }
        $bars = $colour = [];
        foreach (Db::all($this->pdo, 'SELECT p.issue_id, p.hidden, p.spread, ep.episode_id FROM page p
                LEFT JOIN episode_page ep ON ep.page_id = p.id
                WHERE p.issue_id IN (' . implode(',', array_map('intval', $issueIds)) . ') ORDER BY p.issue_id, p.pos') as $p) {
            $issue = (int) $p['issue_id'];
            $c = $p['episode_id'] === null ? null
                : ($colour[$issue][$p['episode_id']] ??= count($colour[$issue] ?? []) % 8);
            $bars[$issue][] = ['c' => $c, 'hidden' => (int) $p['hidden'], 'spread' => (int) $p['spread']];
        }
        return $bars;
    }

    /**
     * The contents list for an issue against what is assigned: expected and actual page counts (a spread counts as
     * two pages), plus assigned stories the list does not name.
     * @param list<array> $pages Library::issuePages() rows
     * @return list<array{story: string, arc_id: ?int, expected: ?float, actual: int, ok: bool}>
     */
    public static function compare(array $issue, array $pages): array
    {
        $actual = [];
        foreach ($pages as $p) {
            if ($p['arc_id'] !== null && !$p['hidden']) {
                $key = $p['series_code'] . '|' . $p['arc_title'];
                $actual[$key] ??= ['story' => Library::storyName($p['series_name'], $p['arc_title']), 'arc_id' => (int) $p['arc_id'], 'n' => 0];
                $actual[$key]['n'] += $p['spread'] ? 2 : 1;
            }
        }
        $rows = [];
        foreach (json_decode((string) $issue['contents'], true) ?? [] as $b) {
            $title = $b['title'] ?: Importer::UNTITLED;
            $key = Importer::seriesCode($b['code'] ?? null, $b['series']) . '|' . $title;
            $expected = $b['pages'] ?? null; // not every contents list gives page counts
            $got = $actual[$key]['n'] ?? 0;
            $rows[] = ['story' => Library::storyName($b['series'], $title), 'arc_id' => $actual[$key]['arc_id'] ?? null,
                'expected' => $expected === null ? null : (float) $expected, 'listed' => true, 'actual' => $got,
                'ok' => $got > 0 && ($expected === null || abs($got - $expected) <= 1.5)];
            unset($actual[$key]);
        }
        foreach ($actual as $a) {
            $rows[] = ['story' => $a['story'], 'arc_id' => $a['arc_id'], 'expected' => null, 'actual' => $a['n'], 'ok' => false];
        }
        return $rows;
    }

    /** Where the scanner's second pass leaves story names it wasn't sure of, for an editor to accept on Check pages. */
    public static function suggestionFile(Imprint $imprint, int $number): string
    {
        return sprintf('%s/suggestions/%04d.txt', $imprint->index, $number);
    }

    /**
     * The suggestions for one issue that still apply: lines "N-M = Series : Title" (scanner positions, 0-based),
     * each after a "// ..." comment saying why it needs a look. A suggestion is dropped once its pages already
     * belong to that story.
     * @return list<array{from: int, to: int, series: string, title: string, note: string, page_ids: list<int>}>
     */
    public static function suggestions(Imprint $imprint, int $number, array $pages): array
    {
        $file = self::suggestionFile($imprint, $number);
        $byPos = array_column($pages, null, 'pos');
        $out = [];
        $note = '';
        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (str_starts_with($line, '//')) {
                $note = preg_match('/\(([^()]*)\)\s*$/', $line, $m) ? $m[1] : '';
                continue;
            }
            if (!preg_match('/^(\d+)-(\d+)\s*=\s*(.+?)(?:\s+:\s+(.+))?$/', trim($line), $m) || (int) $m[2] < (int) $m[1]) {
                continue;
            }
            $in = array_values(array_filter(array_map(fn(int $i) => $byPos[$i] ?? null, range((int) $m[1], (int) $m[2]))));
            $title = $m[4] ?? '';
            $done = array_filter($in, fn(array $p) => strcasecmp((string) $p['series_name'], $m[3]) === 0
                && strcasecmp($p['arc_title'] === Importer::UNTITLED ? '' : (string) $p['arc_title'], $title) === 0);
            if ($in && count($done) < count($in)) {
                $out[] = ['from' => (int) $m[1] + 1, 'to' => (int) $m[2] + 1, 'series' => $m[3], 'title' => $title,
                    'note' => $note, 'page_ids' => array_map(fn(array $p) => (int) $p['id'], $in)];
            }
        }
        return $out;
    }
}
