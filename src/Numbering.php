<?php

declare(strict_types=1);

namespace ComicReader;

/**
 * How an imprint's issue numbers are shown, keyed by its number label ("Issue", "Vol"), from config.php.
 *  - plain:  the number as stored ("Issue 213").
 *  - volume: stored as volume * 1000 + issue (the scanner reads "v3 012" in a file name so). Shown "3.12" while
 *            issues restart in each volume, and as the bare number from 100 up, where numbering carried on across
 *            volumes (a volume 5 that starts at #201 stores 5201, shown as "201").
 * Either way an extra issue filed under the number before it (an annual "12b") is stored as EXTRA + 12 and shown
 * "12b"; issue.seq puts it between 12 and 13.
 */
final class Numbering
{
    /** @var array<string, string> number label => plain | volume */
    private static array $schemes = [];

    public static function register(string $label, string $scheme): void
    {
        self::$schemes[$label] = $scheme;
    }

    public static function isVolume(string $label): bool
    {
        return (self::$schemes[$label] ?? 'plain') === 'volume';
    }

    public const int EXTRA = 100000;

    /** Reading order, as issue.seq stores it: an extra issue half a step after the one it is filed under. */
    public static function seq(int $n): int
    {
        return $n >= self::EXTRA ? ($n - self::EXTRA) * 10 + 5 : $n * 10;
    }

    public static function format(string $label, int|string $n): string
    {
        $n = (int) $n;
        if ($n >= self::EXTRA) {
            return ($n - self::EXTRA) . 'b';
        }
        if (!self::isVolume($label) || $n < 1000) {
            return (string) $n;
        }
        [$volume, $issue] = [intdiv($n, 1000), $n % 1000];
        return $issue >= 100 ? (string) $issue : sprintf('%d.%02d', $volume, $issue);
    }

    /** Turn what someone typed ("3.12", "201", "213") into stored numbers to look for, best guess first. */
    public static function candidates(string $label, string $text): array
    {
        $text = trim($text);
        if (self::isVolume($label) && preg_match('/^(\d+)\.(\d+)$/', $text, $m)) {
            return [(int) $m[1] * 1000 + (int) $m[2]];
        }
        if (preg_match('/^(\d+)b$/i', $text, $m)) {
            return [self::EXTRA + (int) $m[1]];
        }
        if (!preg_match('/^\d+$/', $text)) {
            return [];
        }
        // "201" in a volume scheme: any volume's #201 (the caller picks the one that exists)
        return self::isVolume($label) ? array_map(fn(int $v) => $v * 1000 + (int) $text, range(9, 1)) : [(int) $text];
    }
}
