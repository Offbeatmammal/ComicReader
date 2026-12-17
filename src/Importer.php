<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;
use PDOStatement;

/**
 * Imports the scanner's index files ({index}/issues/NNNN.json) for every configured imprint.
 * Idempotent: unchanged files are skipped by hash, and pages with source = 'manual' are never overwritten.
 */
final class Importer
{
    /** Arc title for story pages with a series but no story title. */
    public const string UNTITLED = '(untitled)';

    /** The code a series is filed under: the contents list's code, or one made from its name. */
    public static function seriesCode(?string $code, string $name): string
    {
        return $code ?? Contents\Story::codeFor($name);
    }

    /** @var array<string, int> */
    private array $seriesIds = [];
    /** @var array<string, int> */
    private array $arcIds = [];
    private array $aliases = []; // "series|title" -> the story it was renamed or merged into, 0 for none
    /** @var array<string, PDOStatement> */
    private array $st = [];

    public function __construct(private readonly PDO $pdo) {}

    /**
     * @param callable(string):void|null $log
     * @return array{imported: int, skipped: int, errors: list<string>}
     */
    public function run(Config $config, ?callable $log = null): array
    {
        $log ??= static fn(string $m) => null;
        [$this->arcIds, $this->aliases] = [[], []]; // stories renamed or merged since the last run
        $result = ['imported' => 0, 'skipped' => 0, 'errors' => []];
        foreach ($config->imprints as $imprint) {
            $imprintId = $this->upsertImprint($imprint);
            foreach ($this->indexFiles($imprint) as $number => $path) {
                try {
                    $done = $this->importIssue($imprintId, $path);
                    $result[$done ? 'imported' : 'skipped']++;
                    if ($done) {
                        $log(sprintf('%s %04d imported', $imprint->code, $number));
                    }
                } catch (\Throwable $e) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    $result['errors'][] = "$path: {$e->getMessage()}";
                    $log("$path: ERROR {$e->getMessage()}");
                }
            }
        }
        $result['emptied'] = $this->pruneEmpty();
        $this->pdo->prepare("INSERT INTO meta(key, value) VALUES ('last_import', ?)
                             ON CONFLICT(key) DO UPDATE SET value = excluded.value")
            ->execute([json_encode($result + ['at' => gmdate('c')])]);
        return $result;
    }

    /**
     * Drop stories left with no pages that no contents list names: "other episodes", and titles a scan read and a
     * later scan reads better ("Star Patrol: 01" is now "Star Patrol"), then series left with no stories. Stories from the
     * contents lists stay even when empty: they show what's missing. A story an edit's undo could bring back is kept.
     * @return int stories and series removed
     */
    private function pruneEmpty(): int
    {
        $arcs = $this->pdo->exec("DELETE FROM arc WHERE number_from IS NULL
                AND NOT EXISTS (SELECT 1 FROM episode e WHERE e.arc_id = arc.id)
                AND NOT EXISTS (SELECT 1 FROM edit_log l WHERE l.payload LIKE '%\"arc_id\":' || arc.id || ',%'
                    OR l.payload LIKE '%\"arc_id\":' || arc.id || '}%')"); // 12 must not match 123
        $series = $this->pdo->exec('DELETE FROM series WHERE group_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM arc WHERE arc.series_id = series.id)
                AND NOT EXISTS (SELECT 1 FROM arc_alias l WHERE l.series_id = series.id)');
        // a reading place in a story that's gone would be a dead "Continue reading" card
        $this->pdo->exec("DELETE FROM bookmark WHERE base LIKE '/read/arc/%'
                AND CAST(substr(base, 11) AS INTEGER) NOT IN (SELECT id FROM arc)");
        return (int) $arcs + (int) $series;
    }

    /** Re-read one issue from the index (after resetToAutomatic()). @return bool false when its index file is gone */
    public function reimport(Imprint $imprint, int $imprintId, int $number): bool
    {
        [$this->arcIds, $this->aliases] = [[], []];
        $path = $this->indexFiles($imprint)[$number] ?? null;
        return $path !== null && $this->importIssue($imprintId, $path);
    }

    /** @return array<int, string> issue number => JSON path */
    private function indexFiles(Imprint $imprint): array
    {
        $files = [];
        foreach (glob($imprint->index . '/issues/[0-9]*.json') ?: [] as $path) {
            $files[(int) basename($path, '.json')] = $path;
        }
        ksort($files);
        return $files;
    }

    private function upsertImprint(Imprint $imprint): int
    {
        $this->pdo->prepare('INSERT INTO imprint(code, name, number_label) VALUES (?, ?, ?)
                             ON CONFLICT(code) DO UPDATE SET name = excluded.name, number_label = excluded.number_label')
            ->execute([$imprint->code, $imprint->name, $imprint->numberLabel]);
        return (int) Db::one($this->pdo, 'SELECT id FROM imprint WHERE code = ?', [$imprint->code])['id'];
    }

    /** @return bool false when the file is unchanged since the last import */
    public function importIssue(int $imprintId, string $path): bool
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('cannot read file');
        }
        $hash = sha1($raw);
        $j = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $number = (int) $j['number'];
        $old = Db::one($this->pdo, 'SELECT src_hash FROM issue WHERE imprint_id = ? AND number = ?', [$imprintId, $number]);
        if ($old !== null && $old['src_hash'] === $hash) {
            return false;
        }

        $this->pdo->beginTransaction();
        $this->stmt('issue', 'INSERT INTO issue(imprint_id, number, file, size, mtime, status, flags, contents, src_hash, imported_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT(imprint_id, number) DO UPDATE SET file = excluded.file, size = excluded.size,
                    mtime = excluded.mtime, flags = excluded.flags, contents = excluded.contents,
                    src_hash = excluded.src_hash, imported_at = excluded.imported_at,
                    status = CASE WHEN issue.status = \'verified\' THEN issue.status ELSE excluded.status END')
            ->execute([$imprintId, $number, $j['file'], $j['size'] ?? null, $j['mtime'] ?? null, $j['status'] ?? 'review',
                json_encode($j['flags'] ?? []), isset($j['contents']) ? json_encode($j['contents']) : null, $hash, gmdate('c')]);
        $issueId = (int) Db::one($this->pdo, 'SELECT id FROM issue WHERE imprint_id = ? AND number = ?', [$imprintId, $number])['id'];

        // Arcs the contents list names for this issue, so arcs know their expected span before every episode is held.
        foreach ($j['contents'] ?? [] as $story) {
            $seriesId = $this->seriesId($imprintId, $story['code'] ?? null, $story['series']);
            $this->arcId($seriesId, $story['title'] ?: self::UNTITLED, $story);
        }

        $pageIds = $this->importPages($issueId, $j['pages'] ?? []);
        $this->importEpisodes($imprintId, $issueId, $j['pages'] ?? [], $pageIds);
        $this->secondLook($issueId, $j['pages'] ?? []);
        $this->pdo->commit();
        return true;
    }

    /**
     * A page a person kept in a story that now looks just like an advert marked in a nearby issue (the scan's
     * "seen_ad", Learned::seenAd()) puts the issue back in the queue with a "second look" flag, verified or not,
     * until an editor verifies it again (Editor::verify() keeps the flag in issue.looked) or changes the page.
     * @param list<array<string, mixed>> $pages
     */
    private function secondLook(int $issueId, array $pages): void
    {
        $issue = Db::one($this->pdo, 'SELECT status, flags, looked FROM issue WHERE id = ?', [$issueId]);
        $looked = json_decode($issue['looked'], true) ?: [];
        $set = [];
        foreach (Db::all($this->pdo, "SELECT pos, kind FROM page WHERE issue_id = ? AND source = 'manual'", [$issueId]) as $r) {
            $set[(int) $r['pos']] = $r['kind'];
        }
        $second = [];
        foreach ($pages as $p) {
            $flag = isset($p['seen_ad']) ? "second look: page {$p['i']} looks like the advert on page {$p['seen_ad'][1]} of issue {$p['seen_ad'][0]}" : null;
            if ($flag !== null && ($set[(int) $p['i']] ?? null) === PageKind::Story->value && !in_array($flag, $looked, true)) {
                $second[] = $flag;
            }
        }
        if ($second) {
            $flags = $issue['status'] === 'verified' ? $second : [...(json_decode($issue['flags'], true) ?: []), ...$second];
            $this->pdo->prepare("UPDATE issue SET status = 'review', flags = ? WHERE id = ?")
                ->execute([json_encode(array_values(array_unique($flags))), $issueId]);
        }
    }

    /** Whether someone split this page's spread with "Split the spread" (an unpair edit not undone). */
    private function splitByHand(int $pageId): bool
    {
        return (bool) Db::one($this->pdo, "SELECT 1 FROM edit_log WHERE action = 'unpair' AND undone = 0
            AND EXISTS (SELECT 1 FROM json_each(edit_log.payload, '$.pages') WHERE json_extract(value, '$.id') = CAST(? AS INTEGER))", [$pageId]);
    }

    /**
     * @param list<array<string, mixed>> $pages
     * @return array<string, array{id: int, manual: bool}> keyed by entry name
     */
    private function importPages(int $issueId, array $pages): array
    {
        $existing = [];
        foreach (Db::all($this->pdo, 'SELECT id, entry, source FROM page WHERE issue_id = ?', [$issueId]) as $r) {
            $existing[$r['entry']] = ['id' => (int) $r['id'], 'manual' => $r['source'] === 'manual'];
        }
        // A spread scanned again as its two halves (index "half_of"): the halves are hidden from reading, manual or not,
        // since hiding is about the page, not its story. "Show again" on a half lasts only until the issue re-imports.
        $update = $this->stmt('page_upd', 'UPDATE page SET pos = ?, w = CASE WHEN pair_with IS NULL THEN ? ELSE w END, h = ?,
                spread = CASE WHEN pair_with IS NULL THEN ? ELSE spread END, thumb = ?, missing = 0,
                hidden = MAX(hidden, ?),
                kind = CASE WHEN source = \'manual\' THEN kind ELSE ? END,
                source = CASE WHEN source = \'manual\' THEN source ELSE ? END
            WHERE id = ?');
        $insert = $this->stmt('page_ins', 'INSERT INTO page(issue_id, entry, pos, w, h, spread, hidden, kind, thumb, source)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');

        $ids = [];
        foreach ($pages as $p) {
            $kind = PageKind::fromIndex($p['kind'] ?? null)->value;
            $source = ($p['source'] ?? 'auto') === 'guess' ? 'guess' : 'auto';
            $common = [(int) $p['i'], $p['w'] ?? null, $p['h'] ?? null, (int) !empty($p['spread']), $p['thumb'] ?? null];
            // hidden too: a scanner page someone confirmed, or one that looks just like one they did (index marker)
            $half = (int) (isset($p['half_of']) || ($p['kind'] ?? null) === 'scanner'
                && (($p['source'] ?? null) === 'manual' || in_array('scanner image', $p['markers'] ?? [], true)));
            if (isset($existing[$p['name']])) {
                $update->execute([...$common, $half, $kind, $source, $existing[$p['name']]['id']]);
                $ids[$p['name']] = $existing[$p['name']];
            } else {
                $insert->execute([$issueId, $p['name'], ...array_slice($common, 0, 4), $half, $kind, $p['thumb'] ?? null, $source]);
                $ids[$p['name']] = ['id' => (int) $this->pdo->lastInsertId(), 'manual' => false];
            }
        }
        // A spread scanned only as two halves (index "pair": the right half's i): the left page shows both, as wide as
        // both at its height (Editor::pair does the same by hand). Manual pages too, as with hiding halves: a page's shape
        // is not its story, and a verified issue otherwise showed the left half alone. Only a spread a person split
        // ("Split the spread", edit_log unpair) stays apart.
        // Limit: a pair the scanner no longer finds stays joined until someone uses "Split the spread".
        $name = array_column($pages, 'name', 'i');
        foreach ($pages as $p) {
            $right = isset($p['pair']) ? ($ids[$name[$p['pair']] ?? ''] ?? null) : null;
            if ($right !== null && !$this->splitByHand($ids[$p['name']]['id'])) {
                $this->stmt('pair', 'UPDATE page SET pair_with = ?, spread = 1,
                        w = w + COALESCE((SELECT CAST(ROUND(r.w * 1.0 * page.h / r.h) AS INTEGER) FROM page r WHERE r.id = ? AND r.h > 0), 0)
                    WHERE id = ? AND pair_with IS NULL')->execute([$right['id'], $right['id'], $ids[$p['name']]['id']]);
            }
        }
        // An archive that gained pages (a better copy replaced it) is checked again: its new pages nobody has seen.
        if ($existing && array_diff_key($ids, $existing)) {
            $this->pdo->prepare("UPDATE issue SET status = 'review' WHERE id = ? AND status = 'verified'")->execute([$issueId]);
        }
        // Entries that vanished from the archive are flagged, never dropped: an edit may refer to them.
        $gone = array_diff_key($existing, $ids);
        if ($gone) {
            $in = implode(',', array_column($gone, 'id'));
            $this->pdo->exec("UPDATE page SET missing = 1 WHERE id IN ($in)");
        }
        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $pages
     * @param array<string, array{id: int, manual: bool}> $pageIds
     */
    private function importEpisodes(int $imprintId, int $issueId, array $pages, array $pageIds): void
    {
        $this->stmt('ep_clear', 'DELETE FROM episode_page WHERE page_id IN
                (SELECT id FROM page WHERE issue_id = ? AND source != \'manual\')')->execute([$issueId]);

        $epStmt = $this->stmt('ep', 'INSERT INTO episode(arc_id, issue_id, number) VALUES (?, ?, ?)
            ON CONFLICT(arc_id, issue_id) DO UPDATE SET
                number = CASE WHEN episode.source = \'manual\' THEN episode.number ELSE excluded.number END');
        $epId = $this->stmt('ep_id', 'SELECT id FROM episode WHERE arc_id = ? AND issue_id = ?');
        $link = $this->stmt('ep_page', 'INSERT INTO episode_page(episode_id, page_id, ord) VALUES (?, ?, ?)');

        foreach ($pages as $p) {
            $ref = $pageIds[$p['name']];
            // a cover can also be its story's first page (index: kind cover with a series)
            $kind = $p['kind'] ?? '';
            if ($ref['manual'] && ($p['series_code'] ?? null) !== null && array_key_exists('episode', $p)) {
                // a checked page keeps its story, but its episode number is the scanner's to give (the site can't set one),
                // so a better count reaches it: six episode 1s in a row went unnoticed (17 Dec 2026)
                $this->stmt('ep_num', 'UPDATE episode SET number = :n WHERE id = (SELECT episode_id FROM episode_page WHERE page_id = :p)
                        AND number IS NOT :n AND arc_id IN (SELECT a.id FROM arc a JOIN series s ON s.id = a.series_id
                            WHERE s.imprint_id = :i AND s.code = :c AND a.title = :t
                        UNION SELECT al.arc_id FROM arc_alias al JOIN series s ON s.id = al.series_id
                            WHERE s.imprint_id = :i AND s.code = :c AND al.title = :t)')
                    ->execute(['n' => $p['episode'], 'p' => $ref['id'], 'i' => $imprintId,
                        'c' => self::seriesCode($p['series_code'], $p['series'] ?? $p['series_code']), 't' => $p['arc'] ?: self::UNTITLED]);
            }
            if ($ref['manual'] || $kind !== PageKind::Story->value && $kind !== PageKind::Cover->value || $p['group'] === null) {
                continue;
            }
            if (($p['series_code'] ?? null) === null && ($p['series'] ?? null) === null) {
                continue; // unassigned story page: shows in the review queue
            }
            $seriesId = $this->seriesId($imprintId, $p['series_code'] ?? null, $p['series'] ?? $p['series_code']);
            $arcId = $this->arcId($seriesId, $p['arc'] ?: self::UNTITLED, null);
            $epStmt->execute([$arcId, $issueId, $p['episode'] ?? null]);
            $epId->execute([$arcId, $issueId]);
            $episodeId = (int) $epId->fetchColumn();
            $epId->closeCursor(); // a cached statement left open holds a read snapshot, and a later write then fails
            $link->execute([$episodeId, $ref['id'], (int) $p['i']]);
        }

        $this->stmt('ep_prune', 'DELETE FROM episode WHERE issue_id = ? AND source != \'manual\'
                AND id NOT IN (SELECT episode_id FROM episode_page)')->execute([$issueId]);
    }

    private function seriesId(int $imprintId, ?string $code, string $name): int
    {
        $name = Contents\Story::repair($name); // garbled on the way in (Latin-1 or Windows-1252)
        $code = self::seriesCode($code, $name);
        $key = "$imprintId|$code";
        if (!isset($this->seriesIds[$key])) {
            $sort = mb_strtolower(preg_replace('/^(the|a|an)\s+/i', '', $name));
            $this->stmt('series', 'INSERT INTO series(imprint_id, code, name, sort_name) VALUES (?, ?, ?, ?)
                ON CONFLICT(imprint_id, code) DO UPDATE SET
                    name = CASE WHEN series.source = \'manual\' THEN series.name ELSE excluded.name END,
                    sort_name = CASE WHEN series.source = \'manual\' THEN series.sort_name ELSE excluded.sort_name END')
                ->execute([$imprintId, $code, $name, $sort]);
            $this->seriesIds[$key] = (int) Db::one($this->pdo,
                'SELECT id FROM series WHERE imprint_id = ? AND code = ?', [$imprintId, $code])['id'];
        }
        return $this->seriesIds[$key];
    }

    /** @param array<string, mixed>|null $story contents list entry; null when only a page names the arc */
    private function arcId(int $seriesId, string $title, ?array $story): int
    {
        $title = Contents\Story::repair($title);
        $key = "$seriesId|$title";
        // a story renamed or merged on the site: the old name leads to the story it became (Editor::renameStory)
        $alias = $this->aliases[$key] ??= (int) (Db::one($this->pdo, 'SELECT arc_id FROM arc_alias WHERE series_id = ? AND title = ?',
            [$seriesId, $title])['arc_id'] ?? 0);
        if ($alias) {
            return $alias;
        }
        if (($story['source'] ?? null) === 'issue list') {
            // a story the issue's own contents page names: it widens the story's span, sets nothing else
            $this->stmt('arcWiden', 'INSERT INTO arc(series_id, title, number_from, number_to, episodes, pages, skip, creators)
                VALUES (?, ?, ?, ?, NULL, NULL, \'[]\', \'[]\')
                ON CONFLICT(series_id, title) DO UPDATE SET
                    number_from = min(coalesce(arc.number_from, excluded.number_from), excluded.number_from),
                    number_to   = max(coalesce(arc.number_to, excluded.number_to), excluded.number_to)
                WHERE arc.source != \'manual\'')
                ->execute([$seriesId, $title, $story['first'] ?? null, $story['last'] ?? null]);
            $this->arcIds[$key] ??= (int) Db::one($this->pdo,
                'SELECT id FROM arc WHERE series_id = ? AND title = ?', [$seriesId, $title])['id'];
        } elseif (!isset($this->arcIds[$key]) || $story !== null) {
            $this->stmt('arc', 'INSERT INTO arc(series_id, title, number_from, number_to, episodes, pages, skip, creators)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT(series_id, title) DO UPDATE SET
                    number_from = coalesce(excluded.number_from, arc.number_from),
                    number_to   = coalesce(excluded.number_to, arc.number_to),
                    episodes  = coalesce(excluded.episodes, arc.episodes),
                    pages     = coalesce(excluded.pages, arc.pages),
                    skip      = CASE WHEN excluded.number_from IS NULL THEN arc.skip ELSE excluded.skip END,
                    creators  = CASE WHEN excluded.number_from IS NULL THEN arc.creators ELSE excluded.creators END
                WHERE arc.source != \'manual\'')
                ->execute([$seriesId, $title, $story['first'] ?? null, $story['last'] ?? null,
                    $story['episodes'] ?? null, null,
                    json_encode($story['skip'] ?? []), json_encode($story['creators'] ?? [])]);
            $this->arcIds[$key] ??= (int) Db::one($this->pdo,
                'SELECT id FROM arc WHERE series_id = ? AND title = ?', [$seriesId, $title])['id'];
        }
        return $this->arcIds[$key];
    }

    private function stmt(string $key, string $sql): PDOStatement
    {
        return $this->st[$key] ??= $this->pdo->prepare($sql);
    }
}
