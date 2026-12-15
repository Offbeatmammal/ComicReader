<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;

/** Read-only queries behind the browse pages. */
final readonly class Library
{
    public function __construct(private PDO $pdo) {}

    public function imprints(): array
    {
        return Db::all($this->pdo, 'SELECT m.*,
                (SELECT COUNT(*) FROM issue i WHERE i.imprint_id = m.id) AS issues,
                (SELECT COUNT(*) FROM series s WHERE s.imprint_id = m.id) AS series
            FROM imprint m ORDER BY m.name');
    }

    public function imprint(string $code): ?array
    {
        // single_story: every issue holds one story (a run with no contents list), so its issues are the way in.
        return Db::one($this->pdo, 'SELECT m.*, EXISTS (SELECT 1 FROM issue WHERE imprint_id = m.id)
                AND NOT EXISTS (SELECT 1 FROM episode e JOIN issue i ON i.id = e.issue_id WHERE i.imprint_id = m.id
                    GROUP BY e.issue_id HAVING COUNT(*) > 1) AS single_story
            FROM imprint m WHERE m.code = ?', [$code]);
    }

    /**
     * Every series of an imprint with its card details. `search` holds the story titles and creators, so the page can
     * filter by them as you type (and the server for browsers without JavaScript): see seriesMatches(). A series with
     * nothing to read is left out: what remains of a story merged elsewhere, or contents-list names no page matched.
     * @param 'name'|'first'|'episodes' $sort
     */
    public function seriesList(int $imprintId, string $sort): array
    {
        $params = ['imp' => $imprintId];
        $where = 's.imprint_id = :imp';
        $order = match ($sort) {
            'first' => 'first_no IS NULL, first_no, s.sort_name',
            'episodes' => 'episodes DESC, s.sort_name',
            default => 's.sort_name',
        };
        return Db::all($this->pdo, "SELECT s.id, s.code, s.name,
                COUNT(DISTINCT a.id) AS arcs, COUNT(DISTINCT e.id) AS episodes,
                (MIN(i.seq) / 10 + CASE MIN(i.seq) % 10 WHEN 5 THEN 100000 ELSE 0 END) AS first_no, (MAX(i.seq) / 10 + CASE MAX(i.seq) % 10 WHEN 5 THEN 100000 ELSE 0 END) AS last_no,
                (SELECT ep.page_id FROM arc a3 JOIN episode e3 ON e3.arc_id = a3.id
                    JOIN issue i3 ON i3.id = e3.issue_id JOIN episode_page ep ON ep.episode_id = e3.id
                    JOIN page p3 ON p3.id = ep.page_id
                    WHERE a3.series_id = s.id AND p3.hidden = 0 AND p3.missing = 0 ORDER BY i3.seq, e3.number, p3.at LIMIT 1) AS cover,
                (SELECT group_concat(a4.title || ' ' || replace(replace(replace(replace(a4.creators, '[', ''), ']', ''), '\"', ''), ',', ' '), ' ')
                    FROM arc a4 WHERE a4.series_id = s.id) AS search
            FROM series s
            LEFT JOIN arc a ON a.series_id = s.id
            LEFT JOIN episode e ON e.arc_id = a.id
            LEFT JOIN issue i ON i.id = e.issue_id
            WHERE $where GROUP BY s.id
            HAVING COUNT(e.id) > 0 ORDER BY $order", $params);
    }

    /**
     * Every story of an imprint for the Series page's live filter, grouped by series: [id, title, search text, range].
     * The search text is the title and creators; filter.js adds the series name, so "patrol moon" finds The Lost
     * Moon, but a story is only listed when a word hits its own title or creators.
     * @return array<int, list<array{0: int, 1: string, 2: string, 3: string}>>
     */
    public function arcIndex(int $imprintId, string $numberLabel): array
    {
        $out = [];
        foreach (Db::all($this->pdo, 'SELECT a.id, a.series_id, a.title, a.creators, a.number_from, a.number_to, s.name
                FROM arc a JOIN series s ON s.id = a.series_id WHERE s.imprint_id = ?
                ORDER BY a.series_id, coalesce(a.number_from, 99999), a.title', [$imprintId]) as $a) {
            $creators = implode(' ', json_decode($a['creators'], true) ?: []);
            $out[(int) $a['series_id']][] = [(int) $a['id'], self::title($a['title']),
                mb_strtolower("{$a['title']} $creators"), numbers($numberLabel, $a['number_from'], $a['number_to'])];
        }
        return $out;
    }

    /** A story's title for display: the importer's "(untitled)" bucket reads "Other episodes". */
    public static function title(string $title, ?string $series = null): string
    {
        return $title !== Importer::UNTITLED ? $title : ($series !== null ? "$series: other episodes" : 'Other episodes');
    }

    /** "Strontium Dog: Portrait of a Mutant", or just the series for its untitled stories. */
    public static function storyName(string $series, string $title): string
    {
        // "Return to Armageddon", not "Return To Armageddon: Return to Armageddon"
        return $title === Importer::UNTITLED || mb_strtolower($title) === mb_strtolower($series) ? $series : "$series: $title";
    }

    /** Does a series card match every word of a search (name, story titles, creators)? Same rule as filter.js. */
    public static function seriesMatches(array $series, string $q): bool
    {
        $hay = mb_strtolower($series['name'] . ' ' . $series['search']);
        foreach (preg_split('/\s+/', mb_strtolower(trim($q)), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (!str_contains($hay, $word)) {
                return false;
            }
        }
        return true;
    }

    public function series(int $id): ?array
    {
        return Db::one($this->pdo, 'SELECT s.*, m.code AS imprint_code, m.name AS imprint_name, m.number_label
            FROM series s JOIN imprint m ON m.id = s.imprint_id WHERE s.id = ?', [$id]);
    }

    /** Arcs of a series in order, each with held/expected counts, missing numbers and a thumbnail strip. */
    public function arcs(array $series): array
    {
        $arcs = Db::all($this->pdo, 'SELECT a.*, MIN(i.seq) AS first_held,
                SUM(i.status NOT IN (\'auto\', \'verified\')) AS unverified
            FROM arc a LEFT JOIN episode e ON e.arc_id = a.id LEFT JOIN issue i ON i.id = e.issue_id
            WHERE a.series_id = ? GROUP BY a.id
            ORDER BY coalesce(CASE WHEN a.number_from >= 100000 THEN (a.number_from - 100000) * 10 + 5 ELSE a.number_from * 10 END, first_held), a.title', [$series['id']]);
        $inLibrary = $this->issueNumbers((int) $series['imprint_id']);
        foreach ($arcs as &$arc) {
            $arc += $this->coverage($arc, $inLibrary);
            $arc['strip'] = Db::all($this->pdo, 'SELECT p.id, p.spread, p.w, p.h FROM episode e
                JOIN issue i ON i.id = e.issue_id JOIN episode_page ep ON ep.episode_id = e.id
                JOIN page p ON p.id = ep.page_id
                WHERE e.arc_id = ? AND e.id = (SELECT e2.id FROM episode e2 JOIN issue i2 ON i2.id = e2.issue_id
                    WHERE e2.arc_id = ? ORDER BY i2.seq, e2.number LIMIT 1)
                    AND p.hidden = 0 AND p.missing = 0
                ORDER BY p.at LIMIT 8', [$arc['id'], $arc['id']]);
        }
        return $arcs;
    }

    public function arc(int $id): ?array
    {
        $arc = Db::one($this->pdo, 'SELECT a.*, s.name AS series_name, s.imprint_id, m.code AS imprint_code,
                m.name AS imprint_name, m.number_label
            FROM arc a JOIN series s ON s.id = a.series_id JOIN imprint m ON m.id = s.imprint_id WHERE a.id = ?', [$id]);
        if ($arc === null) {
            return null;
        }
        $held = Db::all($this->pdo, 'SELECT i.number FROM episode e JOIN issue i ON i.id = e.issue_id WHERE e.arc_id = ?', [$id]);
        $arc['held'] = array_column($held, 'number');
        return $arc + $this->coverage($arc, $this->issueNumbers((int) $arc['imprint_id']));
    }

    /**
     * Every page of an arc in reading order, with its episode. Reader position n (1-based) is the list index + 1.
     * @return list<array{id: int, spread: int, w: ?int, h: ?int, number: int, issue_id: int, status: string, episode_id: int, ep_no: ?int}>
     */
    public function arcPages(int $arcId, int $limit = -1, int $offset = 0): array
    {
        return Db::all($this->pdo, 'SELECT p.id, p.spread, p.w, p.h, p.pos, i.number, i.id AS issue_id, i.status,
                e.id AS episode_id, e.number AS ep_no
            FROM episode e JOIN issue i ON i.id = e.issue_id
            JOIN episode_page ep ON ep.episode_id = e.id JOIN page p ON p.id = ep.page_id
            WHERE e.arc_id = ? AND p.hidden = 0 AND p.missing = 0 ORDER BY i.seq, e.number, p.at LIMIT ? OFFSET ?', [$arcId, $limit, $offset]);
    }

    /** One page of issues with their cover: the first page marked cover, else the first page of the scan. */
    /**
     * Every page of a series in reading order: its stories in order (first issue, then title), each story's
     * episodes by issue. For a long-running series this is many thousands of rows.
     * The whole list goes to the reader at once (~100 bytes a page); page it if a series ever gets slow.
     */
    public function seriesPages(int $seriesId, int $limit = -1, int $offset = 0): array
    {
        return Db::all($this->pdo, 'SELECT p.id, p.spread, p.w, p.h, p.pos, i.number, i.id AS issue_id, e.number AS ep_no,
                a.id AS arc_id, a.title AS arc_title
            FROM arc a JOIN episode e ON e.arc_id = a.id JOIN issue i ON i.id = e.issue_id
            JOIN episode_page ep ON ep.episode_id = e.id JOIN page p ON p.id = ep.page_id
            WHERE a.series_id = ? AND p.hidden = 0 AND p.missing = 0
            ORDER BY coalesce(CASE WHEN a.number_from >= 100000 THEN (a.number_from - 100000) * 10 + 5 ELSE a.number_from * 10 END, (SELECT MIN(i2.seq) FROM episode e2 JOIN issue i2 ON i2.id = e2.issue_id
                WHERE e2.arc_id = a.id)), a.title, i.seq, e.number, p.at LIMIT ? OFFSET ?', [$seriesId, $limit, $offset]);
    }

    /** Page n (1-based) of a read, as the reader numbers them, for a bookmark's thumbnail. */
    public function pageAt(string $kind, int $id, int $n): ?array
    {
        $offset = max(0, $n - 1);
        return match ($kind) {
            'arc' => $this->arcPages($id, 1, $offset)[0] ?? null,
            'series' => $this->seriesPages($id, 1, $offset)[0] ?? null,
            'issue' => Db::one($this->pdo, 'SELECT p.id, p.spread, p.w, p.h FROM page p WHERE p.issue_id = ? AND p.hidden = 0 AND p.missing = 0
                ORDER BY p.id = (SELECT c.id FROM page c WHERE c.issue_id = p.issue_id AND c.kind = \'cover\' AND c.missing = 0
                    ORDER BY c.pos LIMIT 1) DESC, p.at LIMIT 1 OFFSET ?', [$id, $offset]), // issuePages() order
            default => null,
        };
    }

    /** A cover grid page of an imprint's issues; with $unreadFor, only those that account hasn't finished. */
    public function issues(int $imprintId, bool $oldestFirst, int $limit, int $offset, ?int $unreadFor = null): array
    {
        $order = $oldestFirst ? 'ASC' : 'DESC';
        return Db::all($this->pdo, "SELECT i.id, i.number, i.status, c.id AS cover, c.w, c.h, c.spread
            FROM issue i
            LEFT JOIN page c ON c.id = (SELECT p.id FROM page p WHERE p.issue_id = i.id AND p.missing = 0 AND p.hidden = 0
                ORDER BY p.kind = 'cover' DESC, p.pos LIMIT 1)
            WHERE i.imprint_id = ? AND " . self::UNREAD . " ORDER BY i.seq $order LIMIT ? OFFSET ?",
            [$imprintId, $unreadFor, $unreadFor, $limit, $offset]);
    }

    /**
     * Where issue number $n falls in the list: how many issues come before it, the nearest number held (itself when
     * held), newest or oldest first.
     * @return array{0: int, 1: ?int}
     */
    public function issuePosition(int $imprintId, int $n, bool $oldestFirst): array
    {
        $seq = Numbering::seq($n);
        $before = (int) Db::one($this->pdo, 'SELECT COUNT(*) AS n FROM issue WHERE imprint_id = ? AND seq '
            . ($oldestFirst ? '<' : '>') . ' ?', [$imprintId, $seq])['n'];
        $nearest = Db::one($this->pdo, 'SELECT number FROM issue WHERE imprint_id = ? ORDER BY abs(seq - ?), seq LIMIT 1',
            [$imprintId, $seq])['number'] ?? null;
        return [$before, $nearest === null ? null : (int) $nearest];
    }

    /** The first of these numbers this imprint holds, or null. */
    public function firstHeld(int $imprintId, array $numbers): ?int
    {
        foreach ($numbers as $n) {
            if (Db::one($this->pdo, 'SELECT 1 AS x FROM issue WHERE imprint_id = ? AND number = ?', [$imprintId, $n])) {
                return $n;
            }
        }
        return null;
    }

    /** Issue i not finished by account ? (always true when that is null); takes the account id twice. */
    private const string UNREAD = "(? IS NULL OR NOT EXISTS (SELECT 1 FROM finished f WHERE f.account_id = ? AND f.kind = 'issue' AND f.item_id = i.id))";

    public function issueCount(int $imprintId, ?int $unreadFor = null): int
    {
        return (int) Db::one($this->pdo, 'SELECT COUNT(*) AS n FROM issue i WHERE i.imprint_id = ? AND ' . self::UNREAD,
            [$imprintId, $unreadFor, $unreadFor])['n'];
    }

    public function issue(int $id): ?array
    {
        return Db::one($this->pdo, 'SELECT i.*, m.code AS imprint_code, m.name AS imprint_name, m.number_label
            FROM issue i JOIN imprint m ON m.id = i.imprint_id WHERE i.id = ?', [$id]);
    }

    /**
     * Pages of one issue in scan order, each labelled with its episode's series and arc. The first page marked as the
     * cover leads, wherever it was scanned (some archives put it last): later cover pages are back or inner covers.
     */
    public function issuePages(int $issueId, bool $withHidden = false): array
    {
        return Db::all($this->pdo, 'SELECT p.*, e.id AS episode_id, e.number AS ep_no, a.id AS arc_id, a.title AS arc_title,
                s.code AS series_code, s.name AS series_name
            FROM page p LEFT JOIN episode_page ep ON ep.page_id = p.id LEFT JOIN episode e ON e.id = ep.episode_id
            LEFT JOIN arc a ON a.id = e.arc_id LEFT JOIN series s ON s.id = a.series_id
            WHERE p.issue_id = ? AND (? OR p.hidden = 0)
            ORDER BY p.id = (SELECT c.id FROM page c WHERE c.issue_id = p.issue_id AND c.kind = \'cover\' AND c.missing = 0
                ORDER BY c.pos LIMIT 1) DESC, p.at', [$issueId, (int) $withHidden]);
    }

    /** @return array<string, string> series code => name, to put names in scanner flags */
    public function seriesNames(): array
    {
        return array_column(Db::all($this->pdo, 'SELECT code, name FROM series ORDER BY id DESC'), 'name', 'code');
    }

    /** The story after this one in its series, in series-page order (first issue), among stories with episodes held. */
    public function nextArc(int $arcId): ?array
    {
        $arcs = Db::all($this->pdo, 'SELECT a.id, a.title FROM arc a JOIN episode e ON e.arc_id = a.id JOIN issue i ON i.id = e.issue_id
            WHERE a.series_id = (SELECT series_id FROM arc WHERE id = ?)
            GROUP BY a.id ORDER BY coalesce(CASE WHEN a.number_from >= 100000 THEN (a.number_from - 100000) * 10 + 5 ELSE a.number_from * 10 END, MIN(i.seq)), a.title', [$arcId]);
        $k = array_search($arcId, array_map('intval', array_column($arcs, 'id')), true);
        $next = $k === false ? null : ($arcs[$k + 1] ?? null);
        return $next ? ['title' => self::title($next['title'])] + $next : null;
    }

    public function neighbour(array $issue, int $dir): ?int
    {
        $sql = $dir < 0
            ? 'SELECT id FROM issue WHERE imprint_id = ? AND seq < (SELECT seq FROM issue WHERE id = ?) ORDER BY seq DESC LIMIT 1'
            : 'SELECT id FROM issue WHERE imprint_id = ? AND seq > (SELECT seq FROM issue WHERE id = ?) ORDER BY seq LIMIT 1';
        return Db::one($this->pdo, $sql, [$issue['imprint_id'], $issue['id']])['id'] ?? null;
    }

    /**
     * Stories a page of this issue can move to: those with pages in it, then those its contents list names that have
     * none (a story the scanner missed), then those of the issues around it ("in Issue 1").
     * @return list<array{id: int, series: string, title: string, number_from: ?int, number_to: ?int, from?: int}>
     */
    public function issueStories(array $issue): array
    {
        $rows = Db::all($this->pdo, 'SELECT DISTINCT a.id, s.name AS series, a.title, a.number_from, a.number_to
            FROM episode e JOIN arc a ON a.id = e.arc_id JOIN series s ON s.id = a.series_id
            WHERE e.issue_id = ? ORDER BY s.sort_name, a.title', [$issue['id']]);
        $have = array_column($rows, 'id');
        foreach (json_decode((string) $issue['contents'], true) ?? [] as $b) {
            $code = Importer::seriesCode($b['code'] ?? null, $b['series']);
            $arc = Db::one($this->pdo, 'SELECT a.id, s.name AS series, a.title, a.number_from, a.number_to FROM arc a
                JOIN series s ON s.id = a.series_id WHERE s.imprint_id = ? AND s.code = ? AND a.title = ?',
                [$issue['imprint_id'], $code, $b['title'] ?: Importer::UNTITLED]);
            if ($arc !== null && !in_array($arc['id'], $have, true)) {
                $rows[] = $arc;
                $have[] = $arc['id'];
            }
        }
        // a serial carries on: the stories of the three issues before (nearest first), then of the next one
        $near = [...Db::all($this->pdo, 'SELECT id, number FROM issue WHERE imprint_id = ? AND seq < (SELECT seq FROM issue WHERE id = ?)
                ORDER BY seq DESC LIMIT 3', [$issue['imprint_id'], $issue['id']]),
            ...Db::all($this->pdo, 'SELECT id, number FROM issue WHERE imprint_id = ? AND seq > (SELECT seq FROM issue WHERE id = ?)
                ORDER BY seq LIMIT 1', [$issue['imprint_id'], $issue['id']])];
        foreach ($near as $other) {
            foreach (Db::all($this->pdo, 'SELECT DISTINCT a.id, s.name AS series, a.title, a.number_from, a.number_to
                FROM episode e JOIN arc a ON a.id = e.arc_id JOIN series s ON s.id = a.series_id
                WHERE e.issue_id = ? ORDER BY s.sort_name, a.title', [$other['id']]) as $arc) {
                if (!in_array($arc['id'], $have, true)) {
                    $rows[] = $arc + ['from' => (int) $other['number']];
                    $have[] = $arc['id'];
                }
            }
        }
        return $rows;
    }

    /** Stories in an imprint whose title or series matches $q (the story picker's search). */
    public function searchArcs(int $imprintId, string $q, int $limit = 20): array
    {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        return Db::all($this->pdo, "SELECT a.id, s.name AS series, a.title, a.number_from, a.number_to
            FROM arc a JOIN series s ON s.id = a.series_id
            WHERE s.imprint_id = ? AND (a.title LIKE ? ESCAPE '\\' OR s.name LIKE ? ESCAPE '\\')
            ORDER BY s.sort_name, coalesce(a.number_from, 99999), a.title LIMIT $limit", [$imprintId, $like, $like]);
    }

    /**
     * Names to complete "New story" with, so a series is spelt as it already is: series of the imprint containing $q,
     * or with $series the story titles that series already has.
     * @return list<string>
     */
    public function storyNames(int $imprintId, string $q, ?string $series = null): array
    {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        return array_column($series === null
            ? Db::all($this->pdo, "SELECT name FROM series WHERE imprint_id = ? AND name LIKE ? ESCAPE '\\'
                ORDER BY name NOT LIKE ? ESCAPE '\\', sort_name LIMIT 20", [$imprintId, $like, ltrim($like, '%')])
            : Db::all($this->pdo, "SELECT a.title AS name FROM arc a JOIN series s ON s.id = a.series_id
                WHERE s.imprint_id = ? AND s.name = ? AND a.title LIKE ? ESCAPE '\\' AND a.title <> ?
                ORDER BY coalesce(a.number_from, 99999) DESC LIMIT 30", [$imprintId, $series, $like, Importer::UNTITLED]), 'name');
    }

    /** @param list<int> $pageIds @return list<int> the imprints those pages belong to */
    public function pageImprints(array $pageIds): array
    {
        if (!$pageIds) {
            return [];
        }
        return array_map('intval', array_column(Db::all($this->pdo, 'SELECT DISTINCT i.imprint_id FROM page p
            JOIN issue i ON i.id = p.issue_id WHERE p.id IN (' . implode(',', array_map('intval', $pageIds)) . ')'), 'imprint_id'));
    }

    /** Issues awaiting review that these imprints hold (null = all): the header's "Review (N)". */
    public function reviewCount(?array $imprintIds): int
    {
        $sql = "SELECT COUNT(*) AS n FROM issue WHERE status = 'review' AND missing = 0";
        if ($imprintIds !== null) {
            $sql .= $imprintIds ? ' AND imprint_id IN (' . implode(',', array_map('intval', $imprintIds)) . ')' : ' AND 0';
        }
        return (int) Db::one($this->pdo, $sql)['n'];
    }

    /** @param list<int> $issueIds @return array<int, array{id: int, w: ?int, h: ?int, spread: int}> issue id => cover page */
    public function covers(array $issueIds): array
    {
        if (!$issueIds) {
            return [];
        }
        $out = [];
        foreach (Db::all($this->pdo, "SELECT i.id AS issue_id, c.id, c.w, c.h, c.spread FROM issue i
                JOIN page c ON c.id = (SELECT p.id FROM page p WHERE p.issue_id = i.id AND p.hidden = 0 AND p.missing = 0
                    ORDER BY p.kind = 'cover' DESC, p.pos LIMIT 1)
                WHERE i.id IN (" . implode(',', array_map('intval', $issueIds)) . ')') as $r) {
            $out[(int) $r['issue_id']] = $r;
        }
        return $out;
    }

    /** @return array<int, string> imprint id => number label ("Issue") */
    public function numberLabels(): array
    {
        return array_column(Db::all($this->pdo, 'SELECT id, number_label FROM imprint'), 'number_label', 'id');
    }

    /** Story pages in no story, per issue. @return list<array{id: int, number: int, imprint_id: int, n: int, positions: string}> */
    public function unassigned(?array $imprintIds): array
    {
        $rows = Db::all($this->pdo, "SELECT i.id, i.number, i.imprint_id, COUNT(*) AS n, group_concat(p.pos, ', ') AS positions
            FROM page p JOIN issue i ON i.id = p.issue_id
            WHERE p.kind = 'story' AND p.hidden = 0 AND p.missing = 0
              AND NOT EXISTS (SELECT 1 FROM episode_page ep WHERE ep.page_id = p.id)
            GROUP BY i.id ORDER BY i.imprint_id, i.seq");
        return array_values(array_filter($rows, fn(array $r) => $imprintIds === null || in_array((int) $r['imprint_id'], $imprintIds, true)));
    }

    /**
     * Arcs with expected episodes that are in the library but not assigned to them ("missing episodes"),
     * computed in one pass: issue numbers per imprint and held numbers per arc are each read once.
     * @return list<array{arc_id: int, imprint_id: int, story: string, issues: array<int, int>}> issues: number => issue id
     */
    public function missingEpisodes(?array $imprintIds): array
    {
        $library = [];
        foreach (Db::all($this->pdo, 'SELECT id, imprint_id, number FROM issue WHERE missing = 0') as $i) {
            $library[(int) $i['imprint_id']][(int) $i['number']] = (int) $i['id'];
        }
        $out = [];
        foreach (Db::all($this->pdo, "SELECT a.id, a.title, a.number_from, a.number_to, a.episodes, a.skip, s.name, s.imprint_id,
                (SELECT group_concat(i.number) FROM episode e JOIN issue i ON i.id = e.issue_id WHERE e.arc_id = a.id) AS held
                FROM arc a JOIN series s ON s.id = a.series_id
                WHERE a.number_from IS NOT NULL ORDER BY s.sort_name, a.number_from") as $a) {
            $imp = (int) $a['imprint_id'];
            if ($imprintIds !== null && !in_array($imp, $imprintIds, true)) {
                continue;
            }
            $expected = array_diff(range((int) $a['number_from'], (int) $a['number_to']), json_decode($a['skip'], true) ?: []);
            if ($a['episodes'] !== null && count($expected) !== (int) $a['episodes']) {
                continue; // the span and episode count disagree: no reliable expectation
            }
            $held = array_fill_keys(array_map('intval', explode(',', (string) $a['held'])), true);
            $issues = [];
            foreach ($expected as $n) {
                if (!isset($held[$n]) && isset($library[$imp][$n])) {
                    $issues[$n] = $library[$imp][$n];
                }
            }
            if ($issues) {
                $out[] = ['arc_id' => (int) $a['id'], 'imprint_id' => $imp, 'issues' => $issues,
                    'story' => self::storyName($a['name'], $a['title'])];
            }
        }
        return $out;
    }

    /** Page with what the image endpoint needs to find it. */
    public function page(int $id): ?array
    {
        return Db::one($this->pdo, 'SELECT p.*, i.number, i.imprint_id, i.file, i.size AS issue_size, i.mtime AS issue_mtime,
                m.code AS imprint_code, m.number_label, (SELECT q.entry FROM page q WHERE q.id = p.pair_with) AS pair_entry
            FROM page p JOIN issue i ON i.id = p.issue_id JOIN imprint m ON m.id = i.imprint_id WHERE p.id = ?', [$id]);
    }

    public function status(): array
    {
        $count = fn(string $t) => (int) $this->pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        return [
            'counts' => array_combine(
                $tables = ['imprint', 'issue', 'page', 'series', 'arc', 'episode'],
                array_map($count, $tables),
            ),
            'by_status' => Db::all($this->pdo, 'SELECT status, COUNT(*) AS n FROM issue GROUP BY status ORDER BY status'),
            'unassigned' => (int) $this->pdo->query("SELECT COUNT(*) FROM page p WHERE p.kind = 'story' AND p.hidden = 0
                AND NOT EXISTS (SELECT 1 FROM episode_page ep WHERE ep.page_id = p.id)")->fetchColumn(),
            'last_import' => json_decode(
                (string) Db::one($this->pdo, "SELECT value FROM meta WHERE key = 'last_import'")['value'] ?? 'null', true),
        ];
    }

    /** @return array<int, true> issue numbers present for an imprint */
    private function issueNumbers(int $imprintId): array
    {
        $nums = $this->pdo->prepare('SELECT number FROM issue WHERE imprint_id = ? AND missing = 0');
        $nums->execute([$imprintId]);
        return array_fill_keys($nums->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /**
     * Expected numbers = number_from..number_to minus skip, trusted only when that count equals the contents list's episode count
     * Missing ones are split into "in the library but unassigned" and "not in the library".
     * @param array<int, true> $inLibrary
     */
    private function coverage(array $arc, array $inLibrary): array
    {
        $held = array_fill_keys(array_map('intval', $arc['held'] ?? array_column(
            Db::all($this->pdo, 'SELECT i.number FROM episode e JOIN issue i ON i.id = e.issue_id WHERE e.arc_id = ?', [$arc['id']]),
            'number')), true);
        $expected = null;
        if ($arc['number_from'] !== null && $arc['number_to'] !== null) {
            $range = array_diff(range((int) $arc['number_from'], (int) $arc['number_to']), json_decode($arc['skip'], true) ?: []);
            if ($arc['episodes'] === null || count($range) === (int) $arc['episodes']) {
                $expected = array_values($range);
            }
        }
        $missing = $expected === null ? [] : array_values(array_filter($expected, fn(int $n) => !isset($held[$n])));
        return [
            'held_count' => count($held),
            'expected_count' => $expected === null ? $arc['episodes'] : count($expected),
            'unassigned' => array_values(array_filter($missing, fn(int $n) => isset($inLibrary[$n]))),
            'not_in_library' => array_values(array_filter($missing, fn(int $n) => !isset($inLibrary[$n]))),
        ];
    }
}
