<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;

/** Account storage: passwords, imprint access, remember-me tokens. Session handling is in Auth. */
final readonly class Accounts
{
    public const string USERNAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{1,31}$/i';

    public function __construct(private PDO $pdo) {}

    public function find(int $id): ?array
    {
        return Db::one($this->pdo, 'SELECT * FROM account WHERE id = ?', [$id]);
    }

    public function byName(string $username): ?array
    {
        return Db::one($this->pdo, 'SELECT * FROM account WHERE username = ?', [$username]);
    }

    /** Every account with the names of the imprints it may see. */
    public function all(): array
    {
        return Db::all($this->pdo, "SELECT a.*, (SELECT group_concat(m.name, ', ') FROM account_imprint ai
                JOIN imprint m ON m.id = ai.imprint_id WHERE ai.account_id = a.id) AS imprints
            FROM account a ORDER BY a.username");
    }

    /**
     * The account with this name, created without a password if there is none: for sign-in by a proxy, or with no
     * sign-in at all, and for the first superuser (bin/user.php add).
     * @throws \InvalidArgumentException when the name is not a valid username
     */
    public function ensure(string $username, bool $admin = false): array
    {
        if (!preg_match(self::USERNAME_PATTERN, $username)) {
            throw new \InvalidArgumentException('Usernames are 2 to 32 letters, numbers, dots, dashes or underscores.');
        }
        $this->pdo->prepare('INSERT INTO account (username, is_admin, all_imprints) VALUES (?, ?, ?) ON CONFLICT DO NOTHING')
            ->execute([$username, (int) $admin, (int) $admin]);
        return $this->byName($username);
    }

    /** The first superuser, made if there is none yet: everyone is this account when there is no sign-in. */
    public function owner(): array
    {
        return Db::one($this->pdo, 'SELECT * FROM account WHERE is_admin = 1 ORDER BY id LIMIT 1') ?? $this->ensure('reader', true);
    }

    /** @throws \InvalidArgumentException with a message for the form */
    public function create(string $username, string $password, bool $allImprints, array $imprintIds): int
    {
        if (!preg_match(self::USERNAME_PATTERN, $username)) {
            throw new \InvalidArgumentException('Usernames are 2 to 32 letters, numbers, dots, dashes or underscores.');
        }
        if ($this->byName($username) !== null) {
            throw new \InvalidArgumentException('That username is taken.');
        }
        self::check($password);
        $this->pdo->beginTransaction();
        $this->pdo->prepare('INSERT INTO account (username, pass_hash, all_imprints, must_change, password_changed_at)
                VALUES (?, ?, ?, 1, ?)')
            ->execute([$username, password_hash($password, PASSWORD_DEFAULT), (int) $allImprints, time()]);
        $id = (int) $this->pdo->lastInsertId();
        $this->setImprints($id, $allImprints, $imprintIds);
        $this->pdo->commit();
        return $id;
    }

    /**
     * Set a password. $mustChange: set by an admin, so the user picks their own at next sign-in.
     * Every "stay signed in" token goes, and sessions from before now are signed out (Auth::user()).
     * @throws \InvalidArgumentException when the password breaks a rule
     */
    public function setPassword(int $id, string $password, bool $mustChange): void
    {
        self::check($password);
        $this->pdo->prepare('UPDATE account SET pass_hash = ?, must_change = ?, password_changed_at = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $mustChange, time(), $id]);
        $this->pdo->prepare('DELETE FROM remember_token WHERE account_id = ?')->execute([$id]);
    }

    /** @param list<int> $imprintIds ignored when $all */
    public function setImprints(int $id, bool $all, array $imprintIds): void
    {
        $this->pdo->prepare('UPDATE account SET all_imprints = ? WHERE id = ?')->execute([(int) $all, $id]);
        $this->pdo->prepare('DELETE FROM account_imprint WHERE account_id = ?')->execute([$id]);
        if (!$all) {
            $add = $this->pdo->prepare('INSERT OR IGNORE INTO account_imprint (account_id, imprint_id)
                SELECT ?, id FROM imprint WHERE id = ?');
            foreach (array_unique(array_map('intval', $imprintIds)) as $imprintId) {
                $add->execute([$id, $imprintId]);
            }
        }
    }

    /** Which imprints an account sees, and whether it may edit the library. */
    public function setAccess(int $id, bool $allImprints, array $imprintIds, bool $canEdit): void
    {
        $this->pdo->beginTransaction();
        $this->setImprints($id, $allImprints, $imprintIds);
        $this->pdo->prepare('UPDATE account SET can_edit = ? WHERE id = ?')->execute([(int) $canEdit, $id]);
        $this->pdo->commit();
    }

    public function setReaderView(int $id, bool $on): void
    {
        $this->pdo->prepare('UPDATE account SET reader_view = ? WHERE id = ?')->execute([(int) $on, $id]);
    }

    public function setStoriesOnly(int $id, bool $on): void
    {
        $this->pdo->prepare('UPDATE account SET stories_only = ? WHERE id = ?')->execute([(int) $on, $id]);
    }

    public function setHideRead(int $id, bool $on): void
    {
        $this->pdo->prepare('UPDATE account SET hide_read = ? WHERE id = ?')->execute([(int) $on, $id]);
    }

    /** @return array{view: string, oldest: int, page: int, series_sort: string, series_q: string}|null
     *  where this account last was in this imprint */
    public function lastView(int $id, int $imprintId): ?array
    {
        return Db::one($this->pdo, 'SELECT view, oldest, page, series_sort, series_q FROM imprint_view
            WHERE account_id = ? AND imprint_id = ?', [$id, $imprintId]);
    }

    /** The story search last used on a series page, or null. */
    public function seriesSearch(int $id, int $seriesId): ?string
    {
        return Db::one($this->pdo, 'SELECT q FROM series_search WHERE account_id = ? AND series_id = ?',
            [$id, $seriesId])['q'] ?? null;
    }

    public function saveSeriesSearch(int $id, int $seriesId, string $q): void
    {
        $this->pdo->prepare('INSERT INTO series_search (account_id, series_id, q) VALUES (?, ?, ?)
            ON CONFLICT (account_id, series_id) DO UPDATE SET q = excluded.q')->execute([$id, $seriesId, $q]);
    }

    /** The Series view, its sort and its search (the issues grid's sort and page are kept). */
    public function saveSeriesView(int $id, int $imprintId, string $sort, string $q): void
    {
        $this->pdo->prepare("INSERT INTO imprint_view (account_id, imprint_id, view, series_sort, series_q)
            VALUES (?, ?, 'series', ?, ?) ON CONFLICT (account_id, imprint_id) DO UPDATE SET view = 'series',
                series_sort = excluded.series_sort, series_q = excluded.series_q")->execute([$id, $imprintId, $sort, $q]);
    }

    /** Series view keeps the issues grid's sort and page, so switching back returns to them. */
    public function saveView(int $id, int $imprintId, string $view, ?bool $oldest = null, ?int $page = null): void
    {
        $this->pdo->prepare('INSERT INTO imprint_view (account_id, imprint_id, view, oldest, page) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT (account_id, imprint_id) DO UPDATE SET view = excluded.view,
                oldest = coalesce(?, oldest), page = coalesce(?, page)')
            ->execute([$id, $imprintId, $view, (int) ($oldest ?? false), $page ?? 1,
                $oldest === null ? null : (int) $oldest, $page]);
    }

    /** Superusers can always edit; anyone else only when a superuser has ticked "can edit". */
    public static function canEdit(?array $account): bool
    {
        return $account !== null && ($account['is_admin'] || $account['can_edit']);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM account WHERE id = ? AND is_admin = 0')->execute([$id]);
    }

    /** @return list<int>|null imprint ids the account may see; null = all of them */
    public function imprintIds(array $account): ?array
    {
        if ($account['is_admin'] || $account['all_imprints']) {
            return null;
        }
        return array_map('intval', array_column(
            Db::all($this->pdo, 'SELECT imprint_id FROM account_imprint WHERE account_id = ?', [$account['id']]), 'imprint_id'));
    }

    // ---- "stay signed in" tokens -------------------------------------------------------------------------

    /** @return string cookie value selector:validator */
    public function issueToken(int $accountId, int $ttl): string
    {
        $selector = bin2hex(random_bytes(9));
        $validator = bin2hex(random_bytes(32));
        $this->pdo->prepare('DELETE FROM remember_token WHERE expires_at < ?')->execute([time()]);
        $this->pdo->prepare('INSERT INTO remember_token (selector, validator_hash, account_id, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([$selector, hash('sha256', $validator), $accountId, time() + $ttl]);
        return "$selector:$validator";
    }

    /**
     * The account id for a valid cookie value, pushing its expiry back. The token is not replaced: tabs a browser
     * restores together all send the same one, and replacing it signed out every tab but the first.
     */
    public function useToken(string $cookie, int $ttl): ?int
    {
        [$selector, $validator] = explode(':', $cookie, 2) + [1 => ''];
        $row = Db::one($this->pdo, 'SELECT * FROM remember_token WHERE selector = ?', [$selector]);
        if ($row === null || $row['expires_at'] < time() || !hash_equals($row['validator_hash'], hash('sha256', $validator))) {
            return null;
        }
        $this->pdo->prepare('UPDATE remember_token SET expires_at = ? WHERE selector = ?')->execute([time() + $ttl, $selector]);
        return (int) $row['account_id'];
    }

    /** Delete expired "stay signed in" tokens (bin/vacuum.php). */
    public function pruneTokens(): int
    {
        return $this->pdo->exec('DELETE FROM remember_token WHERE expires_at < ' . time());
    }

    public function dropToken(string $cookieOrSelector): void
    {
        $this->pdo->prepare('DELETE FROM remember_token WHERE selector = ?')->execute([strtok($cookieOrSelector, ':')]);
    }

    /** @throws \InvalidArgumentException */
    private static function check(string $password): void
    {
        if ($unmet = Password::unmet($password)) {
            throw new \InvalidArgumentException(Password::needs($unmet));
        }
    }
}
