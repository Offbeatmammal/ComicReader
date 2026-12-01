<?php

declare(strict_types=1);

// Housekeeping, run by bin/nightly.php:
//  - trim {data}/cache to page_cache_bytes, least recently used files first (hits touch the file);
//  - delete sessions idle longer than Auth::IDLE and sign-in counters from earlier windows. Debian's PHP never
//    cleans a custom session folder (session.gc_probability = 0), and bots visiting the public site add files;
//  - delete expired "stay signed in" tokens.

namespace ComicReader;

require dirname(__DIR__) . '/src/bootstrap.php';

$config = boot();
$files = [];
$total = 0;
$dir = $config->data . '/cache';
if (is_dir($dir)) {
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
        $files[$f->getPathname()] = [$f->getMTime(), $f->getSize()];
        $total += $f->getSize();
    }
}
uasort($files, fn(array $a, array $b) => $a[0] <=> $b[0]);
$removed = 0;
foreach ($files as $path => [, $size]) {
    if ($total <= $config->pageCacheBytes) {
        break;
    }
    if (@unlink($path)) {
        $total -= $size;
        $removed++;
    }
}
printf("cache %.1f MB after removing %d files\n", $total / 1024 ** 2, $removed);

/** Delete files in $dir last changed before $before. @return int how many */
$sweep = function (string $dir, int $before): int {
    $n = 0;
    foreach (glob("$dir/*") ?: [] as $f) {
        if (is_file($f) && filemtime($f) < $before && @unlink($f)) {
            $n++;
        }
    }
    return $n;
};
$sessions = $sweep($config->data . '/sessions', time() - Auth::IDLE);
$counters = $sweep($config->data . '/limits', time() - 86400); // windows are 15 minutes; a day is plenty
$tokens = (new Accounts(Db::open($config)))->pruneTokens();
printf("removed %d idle sessions, %d old sign-in counters, %d expired tokens\n", $sessions, $counters, $tokens);
