<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;

final class Db
{
    /** Open the app database and apply any pending migrations/NNN_*.sql files. */
    public static function open(Config $config): PDO
    {
        $path = $config->data . '/comicreader.sqlite';
        $pdo = new PDO('sqlite:' . $path, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
        // Every transaction takes the write lock as it begins, so two writers queue (busy_timeout) instead of one
        // failing: a deferred one that read first cannot write after another commits (an edit during an import).
        $pdo->setAttribute(\Pdo\Sqlite::ATTR_TRANSACTION_MODE, \Pdo\Sqlite::TRANSACTION_MODE_IMMEDIATE);
        self::migrate($pdo);
        return $pdo;
    }

    private static function migrate(PDO $pdo): void
    {
        $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        $files = glob(dirname(__DIR__) . '/migrations/*.sql') ?: [];
        sort($files);
        foreach ($files as $file) {
            $n = (int) basename($file);
            if ($n <= $version) {
                continue;
            }
            $pdo->beginTransaction();
            $pdo->exec(file_get_contents($file));
            $pdo->exec("PRAGMA user_version = $n");
            $pdo->commit();
        }
    }

    /** Fetch all rows for a prepared query. */
    public static function all(PDO $pdo, string $sql, array $params = []): array
    {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function one(PDO $pdo, string $sql, array $params = []): ?array
    {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetch() ?: null;
    }
}
