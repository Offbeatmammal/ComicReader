<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;

/**
 * Library edits: hide or show pages, take pages out of their story as another kind, or move them into a story.
 * Every edit is one transaction and one edit_log row holding a snapshot of the pages before it, so undo() can put
 * them back. Edited pages get source = 'manual', which the importer never overwrites.
 */
final readonly class Editor
{
    public function __construct(private PDO $pdo) {}

    /**
     * @param list<int> $pageIds
     * @param array{kind?: string, arc_id?: int, series?: string, title?: string} $opts series + title: a story by
     *     those names in the pages' title, created (source = 'manual') if there is none yet
     * @return int the edit_log id (for undo)
     * @throws \InvalidArgumentException for an impossible edit
     */
    public function apply(string $action, array $pageIds, array $opts, ?int $accountId): int
    {
        $pageIds = array_values(array_unique(array_map('intval', $pageIds)));
        if (!$pageIds) {
            throw new \InvalidArgumentException('Choose at least one page.');
        }
        if ($action === 'unpair') { // the other half of each spread changes too: snapshot it, so undo hides it again
            $pageIds = $this->withHalves($pageIds);
        }
        $this->pdo->beginTransaction();
        try {
            $before = $this->snapshot($pageIds);
            if (count($before) !== count($pageIds)) {
                throw new \InvalidArgumentException('Some of those pages no longer exist.');
            }
            $in = implode(',', $pageIds);
            $created = [];
            match ($action) {
                'hide', 'show' => $this->pdo->exec('UPDATE page SET hidden = ' . ($action === 'hide' ? 1 : 0)
                    . ", source = 'manual' WHERE id IN ($in)"),
                'kind' => $this->setKind($in, PageKind::tryFrom($opts['kind'] ?? '')
                    ?? throw new \InvalidArgumentException('Choose what kind of page it is.')),
                'pair' => $this->pair($pageIds),
                'place' => $this->place($pageIds, (int) ($opts['after'] ?? -1)),
                'unpair' => $this->unpair($in),
                'assign' => $created = $this->assign($before, trim($opts['series'] ?? '') !== ''
                    ? $this->story($this->imprintOf((int) $before[0]['issue_id']), $opts['series'], $opts['title'] ?? '')
                    : (int) ($opts['arc_id'] ?? 0)),
                default => throw new \InvalidArgumentException('Unknown edit.'),
            };
            $deleted = $this->dropEmptyEpisodes(array_unique(array_column($before, 'issue_id')));
            $this->pdo->prepare('INSERT INTO edit_log (action, payload, account_id) VALUES (?, ?, ?)')
                ->execute([$action, json_encode(['pages' => $before, 'created' => $created, 'deleted' => $deleted]), $accountId]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Mark issues verified, and freeze their pages: every page becomes source = 'manual', so neither a re-import
     * nor an improved scanner changes an issue someone has checked. Undoable like any edit.
     * @param list<int> $issueIds
     */
    public function verify(array $issueIds, ?int $accountId): int
    {
        $issueIds = array_values(array_unique(array_map('intval', $issueIds)));
        if (!$issueIds) {
            throw new \InvalidArgumentException('Nothing to verify.');
        }
        $in = implode(',', $issueIds);
        $this->pdo->beginTransaction();
        try {
            $pageIds = array_map('intval', array_column(Db::all($this->pdo, "SELECT id FROM page WHERE issue_id IN ($in)"), 'id'));
            $payload = ['pages' => $pageIds ? $this->snapshot($pageIds) : [], 'created' => [], 'deleted' => [],
                'issues' => Db::all($this->pdo, "SELECT id, status FROM issue WHERE id IN ($in)")];
            $this->pdo->exec("UPDATE page SET source = 'manual' WHERE issue_id IN ($in)");
            $this->pdo->exec("UPDATE issue SET status = 'verified' WHERE id IN ($in)");
            // its "second look" flags have now been seen, so the Importer doesn't reopen it for them again
            // undoing the verify leaves them seen (issue.looked keeps them)
            foreach (Db::all($this->pdo, "SELECT id, flags, looked FROM issue WHERE id IN ($in)") as $r) {
                $second = array_filter(json_decode($r['flags'] ?? '[]', true) ?: [], fn(string $f) => str_starts_with($f, 'second look:'));
                if ($second) {
                    $looked = array_values(array_unique([...json_decode($r['looked'], true) ?: [], ...$second]));
                    $this->pdo->prepare('UPDATE issue SET looked = ? WHERE id = ?')->execute([json_encode($looked), $r['id']]);
                }
            }
            $this->pdo->prepare('INSERT INTO edit_log (action, payload, account_id) VALUES (?, ?, ?)')
                ->execute(['verify', json_encode($payload), $accountId]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /**
     * Throw away the hand edits of one issue (story assignments, kinds, verified) so the caller can re-import it
     * as the scanner left it. Hidden pages stay hidden: that is about the page, not the story. Logged, not undoable.
     */
    public function resetToAutomatic(int $issueId, ?int $accountId): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("DELETE FROM episode WHERE issue_id = ? AND source = 'manual'")->execute([$issueId]);
            $this->pdo->prepare("UPDATE page SET source = 'auto' WHERE issue_id = ?")->execute([$issueId]);
            $this->pdo->prepare("UPDATE issue SET status = 'review', src_hash = NULL WHERE id = ?")->execute([$issueId]);
            $this->pdo->prepare('INSERT INTO edit_log (action, payload, account_id, undone) VALUES (?, ?, ?, 1)')
                ->execute(['reset', json_encode(['issue' => $issueId]), $accountId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @return list<int> the pages an edit changed (empty for an unknown edit) */
    public function pagesOf(int $logId): array
    {
        $row = Db::one($this->pdo, 'SELECT payload FROM edit_log WHERE id = ?', [$logId]);
        return $row === null ? [] : array_map('intval', array_column(json_decode($row['payload'], true)['pages'] ?? [], 'id'));
    }

    /**
     * Put the pages of one edit back as they were.
     * @return bool false if it was already undone or does not exist
     * @throws \InvalidArgumentException when later edits make it impossible
     */
    public function undo(int $logId): bool
    {
        $row = Db::one($this->pdo, 'SELECT * FROM edit_log WHERE id = ? AND undone = 0', [$logId]);
        if ($row === null) {
            return false;
        }
        $p = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
        $this->pdo->beginTransaction();
        try {
            $this->restore($p);
            $this->pdo->prepare('UPDATE edit_log SET undone = 1 WHERE id = ?')->execute([$logId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e instanceof \PDOException
                ? new \InvalidArgumentException('That edit can’t be undone any more: later edits changed the same stories.') : $e;
        }
        return true;
    }

    private function restore(array $p): void
    {
        if (isset($p['story'])) {
            $this->restoreStory($p['story']);
        }
        $restoreEp = $this->pdo->prepare('INSERT OR IGNORE INTO episode (id, arc_id, issue_id, number, source) VALUES (?, ?, ?, ?, ?)');
        foreach ($p['deleted'] as $e) {
            $restoreEp->execute([$e['id'], $e['arc_id'], $e['issue_id'], $e['number'], $e['source']]);
        }
        $page = $this->pdo->prepare('UPDATE page SET kind = ?, hidden = ?, source = ? WHERE id = ?');
        $shape = $this->pdo->prepare('UPDATE page SET w = ?, spread = ?, pair_with = ? WHERE id = ?'); // older edits lack these
        $placed = $this->pdo->prepare('UPDATE page SET place = ? WHERE id = ?');
        $unlink = $this->pdo->prepare('DELETE FROM episode_page WHERE page_id = ?');
        $link = $this->pdo->prepare('INSERT INTO episode_page (episode_id, page_id, ord) VALUES (?, ?, ?)');
        foreach ($p['pages'] as $s) {
            $page->execute([$s['kind'], $s['hidden'], $s['source'], $s['id']]);
            if (array_key_exists('pair_with', $s)) {
                $shape->execute([$s['w'], $s['spread'], $s['pair_with'], $s['id']]);
            }
            if (array_key_exists('place', $s)) {
                $placed->execute([$s['place'], $s['id']]);
            }
            $unlink->execute([$s['id']]);
            if ($s['episode_id'] !== null) {
                $link->execute([$s['episode_id'], $s['id'], $s['ord']]);
            }
        }
        $status = $this->pdo->prepare('UPDATE issue SET status = ? WHERE id = ?');
        foreach ($p['issues'] ?? [] as $i) {
            $status->execute([$i['status'], $i['id']]);
        }
        if ($p['created']) {
            $this->pdo->exec('DELETE FROM episode WHERE id IN (' . implode(',', array_map('intval', $p['created']))
                . ') AND id NOT IN (SELECT episode_id FROM episode_page)');
        }
    }

    /** @return list<array{id: int, issue_id: int, kind: string, hidden: int, source: string, episode_id: ?int, ord: ?int}> */
    private function snapshot(array $pageIds): array
    {
        return Db::all($this->pdo, 'SELECT p.id, p.issue_id, p.kind, p.hidden, p.source, p.w, p.spread, p.pair_with, p.place, ep.episode_id, ep.ord
            FROM page p LEFT JOIN episode_page ep ON ep.page_id = p.id
            WHERE p.id IN (' . implode(',', $pageIds) . ')');
    }

    /**
     * Two pages that are the halves of one spread (scanned apart, with no scan of the whole) read as one: the left page
     * shows both side by side (Images) and becomes a spread, as wide as both at its height; the right one is hidden.
     * @param list<int> $pageIds
     */
    private function pair(array $pageIds): void
    {
        $halves = Db::all($this->pdo, 'SELECT id, issue_id, w, h, pair_with FROM page WHERE id IN ('
            . implode(',', $pageIds) . ') ORDER BY at, pos');
        if (count($halves) !== 2 || $halves[0]['issue_id'] !== $halves[1]['issue_id']) {
            throw new \InvalidArgumentException('Tick the two halves of one spread, in the same issue.');
        }
        [$l, $r] = $halves;
        $joined = (int) Db::one($this->pdo, 'SELECT COUNT(*) AS n FROM page WHERE pair_with IN (?, ?)', [$l['id'], $r['id']])['n'];
        if ($l['pair_with'] !== null || $r['pair_with'] !== null || $joined) {
            throw new \InvalidArgumentException('One of those pages is already half of a spread: split it first.');
        }
        $w = $l['w'] && $l['h'] && $r['w'] && $r['h'] ? $l['w'] + (int) round($r['w'] * $l['h'] / $r['h']) : $l['w'];
        $this->pdo->prepare("UPDATE page SET pair_with = ?, w = ?, spread = 1, source = 'manual' WHERE id = ?")
            ->execute([$r['id'], $w, $l['id']]);
        $this->pdo->prepare("UPDATE page SET hidden = 1, source = 'manual' WHERE id = ?")->execute([$r['id']]);
    }

    /**
     * Pages scanned out of order (a story's first page filed at the back) read after page $after (as the sheet
     * numbers them, from 1; 0 puts them first). Only the reading order moves (page.place): pos stays the scan order,
     * which the scanner's flags count in.
     * Limit: the scanner still cuts in scan order, so a move doesn't change what it reads next time.
     * @param list<int> $pageIds
     */
    private function place(array $pageIds, int $after): void
    {
        $issues = array_unique(array_column(Db::all($this->pdo, 'SELECT issue_id FROM page WHERE id IN ('
            . implode(',', $pageIds) . ')'), 'issue_id'));
        if (count($issues) !== 1 || $after < 0) {
            throw new \InvalidArgumentException('Choose pages of one issue, and the page to put them after.');
        }
        $rows = Db::all($this->pdo, 'SELECT id, pos, at FROM page WHERE issue_id = ? AND missing = 0 ORDER BY at, pos', [$issues[0]]);
        $moving = array_values(array_filter($rows, fn(array $r) => in_array((int) $r['id'], $pageIds, true)));
        $staying = array_values(array_filter($rows, fn(array $r) => !in_array((int) $r['id'], $pageIds, true)));
        if ($after === 0) {
            $lo = (float) ($rows[0]['at'] ?? 0) - 1;
        } else {
            $target = array_find($rows, fn(array $r) => (int) $r['pos'] === $after - 1)
                ?? throw new \InvalidArgumentException("There is no page $after in this issue.");
            if (in_array((int) $target['id'], $pageIds, true)) {
                throw new \InvalidArgumentException('Put the pages after a page you have not ticked.');
            }
            $lo = (float) $target['at'];
        }
        $next = array_find($staying, fn(array $r) => (float) $r['at'] > $lo);
        $hi = $next !== null ? (float) $next['at'] : $lo + 1;
        $set = $this->pdo->prepare("UPDATE page SET place = ?, source = 'manual' WHERE id = ?");
        foreach ($moving as $k => $r) { // in their reading order, evenly between the page and the one after it
            $set->execute([$lo + ($hi - $lo) * ($k + 1) / (count($moving) + 1), $r['id']]);
        }
    }

    /** Split joined spreads among these pages (either half ticked) back into two pages, both shown. */
    private function unpair(string $in): void
    {
        $lefts = Db::all($this->pdo, "SELECT l.id, l.w, l.h, r.id AS rid, r.w AS rw, r.h AS rh FROM page l JOIN page r ON r.id = l.pair_with
            WHERE l.id IN ($in) OR r.id IN ($in)");
        if (!$lefts) {
            throw new \InvalidArgumentException('None of those pages is half of a joined spread.');
        }
        foreach ($lefts as $s) {
            $w = $s['w'] && $s['h'] && $s['rw'] && $s['rh'] ? $s['w'] - (int) round($s['rw'] * $s['h'] / $s['rh']) : $s['w'];
            $this->pdo->prepare("UPDATE page SET pair_with = NULL, w = ?, spread = 0, source = 'manual' WHERE id = ?")->execute([$w, $s['id']]);
            $this->pdo->prepare("UPDATE page SET hidden = 0, source = 'manual' WHERE id = ?")->execute([$s['rid']]);
        }
    }

    /** @param list<int> $pageIds @return list<int> these pages and the other half of any joined spread among them */
    private function withHalves(array $pageIds): array
    {
        $in = implode(',', $pageIds);
        $more = Db::all($this->pdo, "SELECT id, pair_with FROM page WHERE (id IN ($in) AND pair_with IS NOT NULL) OR pair_with IN ($in)");
        return array_values(array_unique([...$pageIds, ...array_map('intval', array_merge(array_column($more, 'id'), array_column($more, 'pair_with')))]));
    }

    private function setKind(string $in, PageKind $kind): void
    {
        if ($kind === PageKind::Story) {
            throw new \InvalidArgumentException('To put a page in a story, move it to that story.');
        }
        // a confirmed scanner page (the scan group's credit page) is no part of the comic: hidden from reading too
        $hide = $kind === PageKind::Scanner ? ', hidden = 1' : '';
        $this->pdo->prepare("UPDATE page SET kind = ?, source = 'manual'$hide WHERE id IN ($in)")->execute([$kind->value]);
        $this->pdo->exec("DELETE FROM episode_page WHERE page_id IN ($in)");
    }

    /**
     * Each page joins the arc's episode for its own issue, created if needed, in scan order (ord = page position).
     * @return list<int> ids of episodes created
     */
    private function assign(array $pages, int $arcId): array
    {
        $arc = Db::one($this->pdo, 'SELECT a.id, s.imprint_id FROM arc a JOIN series s ON s.id = a.series_id WHERE a.id = ?', [$arcId])
            ?? throw new \InvalidArgumentException('Choose a story to move the pages to.');
        $created = [];
        $find = $this->pdo->prepare('SELECT id FROM episode WHERE arc_id = ? AND issue_id = ?');
        foreach ($pages as $p) {
            $issue = Db::one($this->pdo, 'SELECT imprint_id FROM issue WHERE id = ?', [$p['issue_id']]);
            if ((int) $issue['imprint_id'] !== (int) $arc['imprint_id']) {
                throw new \InvalidArgumentException('Pages can only move to a story in the same title.');
            }
            $find->execute([$arcId, $p['issue_id']]);
            $episodeId = $find->fetchColumn();
            if ($episodeId === false) {
                $this->pdo->prepare("INSERT INTO episode (arc_id, issue_id, source) VALUES (?, ?, 'manual')")
                    ->execute([$arcId, $p['issue_id']]);
                $episodeId = $created[] = (int) $this->pdo->lastInsertId();
            }
            $this->pdo->prepare('DELETE FROM episode_page WHERE page_id = ?')->execute([$p['id']]);
            $this->pdo->prepare('INSERT INTO episode_page (episode_id, page_id, ord)
                SELECT ?, id, pos FROM page WHERE id = ?')->execute([$episodeId, $p['id']]);
        }
        $in = implode(',', array_column($pages, 'id'));
        // the issue's front cover stays its cover: moved into a story, it is both (some comics open a story on it)
        $this->pdo->exec("UPDATE page SET kind = CASE WHEN kind = 'cover' AND NOT EXISTS (SELECT 1 FROM page c
                WHERE c.issue_id = page.issue_id AND c.kind = 'cover' AND c.missing = 0 AND c.pos < page.pos)
                THEN 'cover' ELSE 'story' END, source = 'manual' WHERE id IN ($in)");
        return $created;
    }

    /**
     * The story called "$series : $title" in an issue's title, made if it doesn't exist. A new series or story is
     * source = 'manual', so imports leave it alone; an empty one is pruned by the next import once no edit names it.
     */
    private function story(int $imprintId, string $series, string $title): int
    {
        $series = trim(preg_replace('/\s+/', ' ', $series));
        $title = trim(preg_replace('/\s+/', ' ', $title)) ?: Importer::UNTITLED;
        if (mb_strlen($series) > 100 || mb_strlen($title) > 200) {
            throw new \InvalidArgumentException('That name is too long.');
        }
        $seriesId = Db::one($this->pdo, 'SELECT id FROM series WHERE imprint_id = ? AND name = ? COLLATE NOCASE',
            [$imprintId, $series])['id'] ?? null;
        if ($seriesId === null) {
            $code = Importer::seriesCode(null, $series);
            if ($code === '') {
                throw new \InvalidArgumentException('Give the series a name with letters or numbers in it.');
            }
            $this->pdo->prepare("INSERT INTO series (imprint_id, code, name, sort_name, source) VALUES (?, ?, ?, ?, 'manual')
                ON CONFLICT (imprint_id, code) DO NOTHING")
                ->execute([$imprintId, $code, $series, mb_strtolower(preg_replace('/^(the|a|an)\s+/i', '', $series))]);
            $seriesId = Db::one($this->pdo, 'SELECT id FROM series WHERE imprint_id = ? AND code = ?', [$imprintId, $code])['id'];
        }
        $arcId = Db::one($this->pdo, 'SELECT id FROM arc WHERE series_id = ? AND title = ? COLLATE NOCASE',
            [$seriesId, $title])['id'] ?? null;
        if ($arcId === null) {
            $this->pdo->prepare("INSERT INTO arc (series_id, title, source) VALUES (?, ?, 'manual')")->execute([$seriesId, $title]);
            $arcId = $this->pdo->lastInsertId();
        }
        return (int) $arcId;
    }

    private function imprintOf(int $issueId): int
    {
        return (int) Db::one($this->pdo, 'SELECT imprint_id FROM issue WHERE id = ?', [$issueId])['imprint_id'];
    }

    /**
     * Rename a story, or merge it into the story that already has the new name (in its series or another): its pages
     * move there (source = 'manual', so a re-import keeps them under the new name), the expected
     * span joins the other's, and the old story goes. An alias sends imports that still use the old name (the
     * contents list, pages not yet checked) to the new one. One edit_log row; undo() puts it all back.
     * @return array{0: int, 1: int} the story it is now, and the edit_log id
     * @throws \InvalidArgumentException for an impossible edit
     */
    public function renameStory(int $arcId, string $series, string $title, ?int $accountId): array
    {
        $this->pdo->beginTransaction();
        try {
            $src = Db::one($this->pdo, 'SELECT a.*, s.imprint_id FROM arc a JOIN series s ON s.id = a.series_id WHERE a.id = ?', [$arcId])
                ?? throw new \InvalidArgumentException('That story no longer exists.');
            $existing = Db::one($this->pdo, 'SELECT a.id FROM arc a JOIN series s ON s.id = a.series_id
                WHERE s.imprint_id = ? AND s.name = ? COLLATE NOCASE AND a.title = ? COLLATE NOCASE',
                [$src['imprint_id'], trim($series), trim($title) ?: Importer::UNTITLED]);
            if ($existing !== null && (int) $existing['id'] === $arcId) {
                // the same story: only its spelling changes ("The Lost moon" -> "The Lost Moon")
                if (trim($title) === $src['title'] || trim($title) === '') {
                    throw new \InvalidArgumentException('That is its name already.');
                }
                $this->pdo->prepare('UPDATE arc SET title = ?, source = \'manual\' WHERE id = ?')->execute([trim($title), $arcId]);
                $pages = array_column(Db::all($this->pdo, 'SELECT ep.page_id FROM episode e JOIN episode_page ep ON ep.episode_id = e.id
                    WHERE e.arc_id = ?', [$arcId]), 'page_id');
                $before = $pages ? $this->snapshot(array_map('intval', $pages)) : [];
                if ($pages) {
                    $this->pdo->exec("UPDATE page SET source = 'manual' WHERE id IN (" . implode(',', array_map('intval', $pages)) . ')');
                }
                $this->pdo->prepare('INSERT INTO arc_alias (series_id, title, arc_id) VALUES (?, ?, ?)
                    ON CONFLICT (series_id, title) DO UPDATE SET arc_id = excluded.arc_id')->execute([$src['series_id'], $src['title'], $arcId]);
                $payload = ['pages' => $before, 'created' => [], 'deleted' => [], 'story' => ['retitled' => $src]];
                $target = $arcId;
            } else {
                $target = $this->story((int) $src['imprint_id'], $series, $title);
                $to = Db::one($this->pdo, 'SELECT * FROM arc WHERE id = ?', [$target]);
                $issues = array_column(Db::all($this->pdo, 'SELECT issue_id FROM episode WHERE arc_id = ?', [$arcId]), 'issue_id');
                $pages = array_map('intval', array_column(Db::all($this->pdo, 'SELECT ep.page_id FROM episode e
                    JOIN episode_page ep ON ep.episode_id = e.id WHERE e.arc_id = ?', [$arcId]), 'page_id'));
                $before = $pages ? $this->snapshot($pages) : [];
                $numbers = array_column(Db::all($this->pdo, 'SELECT issue_id, number FROM episode WHERE arc_id = ?', [$arcId]), 'number', 'issue_id');
                $created = $before ? $this->assign($before, $target) : [];
                $number = $this->pdo->prepare('UPDATE episode SET number = ? WHERE id = ? AND number IS NULL');
                foreach ($created as $ep) { // a new episode keeps the number it had ("Ep 3")
                    $issueId = Db::one($this->pdo, 'SELECT issue_id FROM episode WHERE id = ?', [$ep])['issue_id'];
                    $number->execute([$numbers[$issueId] ?? null, $ep]);
                }
                $deleted = $issues ? $this->dropEmptyEpisodes($issues) : [];
                // the expected span: the other story's, widened to cover this one's
                if ($src['number_from'] !== null) {
                    $this->pdo->prepare('UPDATE arc SET number_from = min(coalesce(number_from, ?), ?), number_to = max(coalesce(number_to, ?), ?),
                        episodes = CASE WHEN number_from IS NULL THEN ? ELSE episodes + coalesce(?, 0) END,
                        pages = CASE WHEN number_from IS NULL THEN ? ELSE pages + coalesce(?, 0) END,
                        skip = CASE WHEN number_from IS NULL THEN ? ELSE skip END,
                        creators = CASE WHEN number_from IS NULL THEN ? ELSE creators END WHERE id = ?')
                        ->execute([$src['number_from'], $src['number_from'], $src['number_to'], $src['number_to'], $src['episodes'],
                            $src['episodes'], $src['pages'], $src['pages'], $src['skip'], $src['creators'], $target]);
                }
                $repointed = array_column(Db::all($this->pdo, 'SELECT id FROM arc_alias WHERE arc_id = ?', [$arcId]), 'id');
                $this->pdo->prepare('UPDATE arc_alias SET arc_id = ? WHERE arc_id = ?')->execute([$target, $arcId]);
                $this->pdo->prepare('INSERT INTO arc_alias (series_id, title, arc_id) VALUES (?, ?, ?)
                    ON CONFLICT (series_id, title) DO UPDATE SET arc_id = excluded.arc_id')->execute([$src['series_id'], $src['title'], $target]);
                $this->pdo->prepare('DELETE FROM arc WHERE id = ?')->execute([$arcId]);
                unset($src['imprint_id']);
                $payload = ['pages' => $before, 'created' => $created, 'deleted' => $deleted,
                    'story' => ['merged' => $src, 'into' => $to, 'repointed' => $repointed]];
            }
            $this->pdo->prepare('INSERT INTO edit_log (action, payload, account_id) VALUES (?, ?, ?)')
                ->execute(['story', json_encode($payload), $accountId]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
            return [$target, $id];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Undo renameStory(): the old story back first, so its episodes and pages have somewhere to go. */
    private function restoreStory(array $s): void
    {
        if (isset($s['retitled'])) {
            $this->pdo->prepare('UPDATE arc SET title = ?, source = ? WHERE id = ?')
                ->execute([$s['retitled']['title'], $s['retitled']['source'], $s['retitled']['id']]);
            $this->pdo->prepare('DELETE FROM arc_alias WHERE series_id = ? AND title = ?')
                ->execute([$s['retitled']['series_id'], $s['retitled']['title']]);
            return;
        }
        $a = $s['merged'];
        $this->pdo->prepare('INSERT INTO arc (' . implode(', ', array_keys($a)) . ') VALUES ('
            . implode(', ', array_fill(0, count($a), '?')) . ')')->execute(array_values($a));
        $to = $s['into'];
        $this->pdo->prepare('UPDATE arc SET number_from = ?, number_to = ?, episodes = ?, pages = ?, skip = ?, creators = ? WHERE id = ?')
            ->execute([$to['number_from'], $to['number_to'], $to['episodes'], $to['pages'], $to['skip'], $to['creators'], $to['id']]);
        $this->pdo->prepare('DELETE FROM arc_alias WHERE series_id = ? AND title = ?')->execute([$a['series_id'], $a['title']]);
        if ($s['repointed']) {
            $this->pdo->exec("UPDATE arc_alias SET arc_id = {$a['id']} WHERE id IN (" . implode(',', array_map('intval', $s['repointed'])) . ')');
        }
    }

    /** The story a rename or merge (renameStory) started from, 0 for any other edit. */
    public function storyOf(int $logId): int
    {
        $s = json_decode(Db::one($this->pdo, 'SELECT payload FROM edit_log WHERE id = ?', [$logId])['payload'] ?? '{}', true)['story'] ?? [];
        return (int) ($s['merged']['id'] ?? $s['retitled']['id'] ?? 0);
    }

    /** The story a page is in, 0 if none. */
    public function arcOf(int $pageId): int
    {
        return (int) (Db::one($this->pdo, 'SELECT e.arc_id FROM episode_page ep JOIN episode e ON e.id = ep.episode_id
            WHERE ep.page_id = ?', [$pageId])['arc_id'] ?? 0);
    }

    /** Episodes left with no pages are removed (so arcs don't count them as held). @return list<array> their rows */
    private function dropEmptyEpisodes(array $issueIds): array
    {
        $in = implode(',', array_map('intval', $issueIds));
        $empty = Db::all($this->pdo, "SELECT * FROM episode WHERE issue_id IN ($in)
            AND id NOT IN (SELECT episode_id FROM episode_page)");
        if ($empty) {
            $this->pdo->exec('DELETE FROM episode WHERE id IN (' . implode(',', array_column($empty, 'id')) . ')');
        }
        return $empty;
    }
}
