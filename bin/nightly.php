<?php

declare(strict_types=1);

// The scheduled job (see deploy/): scan and import, tidy up, and back up the database (one copy per weekday, so a
// week's worth is kept). What it is doing goes to {data}/nightly.json for the Status page.
// Run as the web server's user: php bin/nightly.php

namespace ComicReader;

require dirname(__DIR__) . '/src/bootstrap.php';

$config = boot();
$started = time();
$status = 0;
$note = function (string $step, ?int $finished = null) use ($config, $started, &$status): void {
    file_put_contents($config->data . '/nightly.json', json_encode(['started' => $started, 'updated' => time(),
        'step' => $step, 'status' => $status, 'finished' => $finished]));
    echo "== $step\n";
};
$run = function (string $script) use (&$status): void {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . "/$script"), $code);
    $status = $status ?: $code;
};

@unlink($config->data . '/scan-now'); // a "Scan now" request (Status page) is served by this run
$note('scanning');
$run('scan.php');
$note('matching reprinted pages'); // sharper copies from collected editions (imprints with 'reprints')
$run('alt-pages.php');
$note('tidying up');
$run('vacuum.php');
$note('backing up');
$backups = $config->data . '/backups';
if (!is_dir($backups)) {
    mkdir($backups, 0770);
}
$backup = "$backups/comicreader-" . date('D') . '.sqlite';
@unlink($backup);
$pdo = Db::open($config);
$pdo->exec('VACUUM INTO ' . $pdo->quote($backup));
$note('done', time());
exit($status);
