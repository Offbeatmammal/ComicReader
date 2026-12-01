<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;

/**
 * Per-account reading places: saved as pages turn; pinned ones are bookmarks, the rest the latest few reads.
 * A place resumes at the furthest page reached ("page" in what get()/all() return), so looking back at an earlier
 * page doesn't lose it; "latest" is the page last viewed. restart() starts a read over (Read again).
 */
final readonly class Bookmarks
{
    public const string BASE_PATTERN = '#^/read/(arc|series|issue)/(\d+)/$#';
    private const int KEEP_RECENT = 12;

    public function __construct(private PDO $pdo) {}

    /** Record the page reached; $pin true/false sets or clears the bookmark, null leaves it as it is. */
    public function save(int $accountId, string $base, string $title, int $page, int $total, ?bool $pin = null, ?string $label = null): void
    {
        // SQLite evaluates every SET expression against the row as it was, so the label test sees the old furthest
        $this->pdo->prepare('INSERT INTO bookmark (account_id, base, title, page, furthest, total, pinned, updated_at, label)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT(account_id, base) DO UPDATE SET title = excluded.title, page = excluded.page,
                    furthest = max(coalesce(bookmark.furthest, 0), excluded.page),
                    total = excluded.total, updated_at = excluded.updated_at,
                    label = CASE WHEN excluded.page >= coalesce(bookmark.furthest, 0) THEN coalesce(excluded.label, bookmark.label)
                        ELSE bookmark.label END,
                    pinned = CASE WHEN ? IS NULL THEN bookmark.pinned ELSE excluded.pinned END')
            ->execute([$accountId, $base, $title, $page = max(1, $page), $page, max(1, $total), (int) $pin, time(), $label,
                $pin === null ? null : 1]);
        // Recent (unpinned) reads beyond the latest few are forgotten.
        $this->pdo->prepare('DELETE FROM bookmark WHERE account_id = ? AND pinned = 0 AND base NOT IN
                (SELECT base FROM bookmark WHERE account_id = ? AND pinned = 0 ORDER BY updated_at DESC LIMIT ?)')
            ->execute([$accountId, $accountId, self::KEEP_RECENT]);
    }

    public function get(int $accountId, string $base): ?array
    {
        $row = Db::one($this->pdo, 'SELECT * FROM bookmark WHERE account_id = ? AND base = ?', [$accountId, $base]);
        return $row ? self::resume($row) : null;
    }

    /** Bookmarks first, then recent reads; each newest first. */
    public function all(int $accountId): array
    {
        return array_map(self::resume(...), Db::all($this->pdo,
            'SELECT * FROM bookmark WHERE account_id = ? ORDER BY pinned DESC, updated_at DESC', [$accountId]));
    }

    /** @param list<string> $bases @return array<string, array> the account's places among these reads, by base */
    public function among(int $accountId, array $bases): array
    {
        if (!$bases) {
            return [];
        }
        $in = implode(',', array_fill(0, count($bases), '?'));
        $rows = Db::all($this->pdo, "SELECT * FROM bookmark WHERE account_id = ? AND base IN ($in)", [$accountId, ...$bases]);
        return array_column(array_map(self::resume(...), $rows), null, 'base');
    }

    /** Start a read over: the furthest page goes back to the first ("Read again", "Read from the start"). */
    public function restart(int $accountId, string $base): void
    {
        $this->pdo->prepare('UPDATE bookmark SET furthest = 1, page = 1, label = NULL WHERE account_id = ? AND base = ?')
            ->execute([$accountId, $base]);
        if ([$kind, $id] = self::parse($base) ?? [null, 0]) {
            $this->unfinish($accountId, $kind, $id);
        }
    }

    /** A story or issue read to the end, or marked read. */
    public function finish(int $accountId, string $kind, int $id): void
    {
        if (in_array($kind, ['arc', 'issue'], true)) {
            $this->pdo->prepare('INSERT INTO finished (account_id, kind, item_id, at) VALUES (?, ?, ?, ?)
                    ON CONFLICT DO UPDATE SET at = excluded.at')->execute([$accountId, $kind, $id, time()]);
        }
    }

    /** Mark unread: forget that it was finished and where the read had got to. */
    public function unfinish(int $accountId, string $kind, int $id, bool $forgetPlace = false): void
    {
        $this->pdo->prepare('DELETE FROM finished WHERE account_id = ? AND kind = ? AND item_id = ?')->execute([$accountId, $kind, $id]);
        if ($forgetPlace) {
            $this->pdo->prepare('DELETE FROM bookmark WHERE account_id = ? AND base = ? AND pinned = 0')
                ->execute([$accountId, "/read/$kind/$id/"]);
        }
    }

    /** @return array<int, true> the ids of this kind the account has finished */
    public function finished(int $accountId, string $kind): array
    {
        return array_fill_keys(array_map('intval', array_column(Db::all($this->pdo,
            'SELECT item_id FROM finished WHERE account_id = ? AND kind = ?', [$accountId, $kind]), 'item_id')), true);
    }

    /** Put a read on the list without opening it ("Up next" after finishing the issue before); no-op if it's there. */
    public function offer(int $accountId, string $base, string $title, int $total): void
    {
        $this->pdo->prepare('INSERT INTO bookmark (account_id, base, title, page, furthest, total, pinned, updated_at)
                VALUES (?, ?, ?, 1, 0, ?, 0, ?) ON CONFLICT DO NOTHING')->execute([$accountId, $base, $title, max(1, $total), time()]);
    }

    private static function resume(array $row): array
    {
        return ['latest' => (int) $row['page'], 'page' => max((int) $row['page'], (int) ($row['furthest'] ?? 0))] + $row;
    }

    public function remove(int $accountId, string $base): void
    {
        $this->pdo->prepare('DELETE FROM bookmark WHERE account_id = ? AND base = ?')->execute([$accountId, $base]);
    }

    /** @return array{0: string, 1: int}|null the kind (arc|series|issue) and id a reader base points at */
    public static function parse(string $base): ?array
    {
        return preg_match(self::BASE_PATTERN, $base, $m) ? [$m[1], (int) $m[2]] : null;
    }
}
