<?php

declare(strict_types=1);

// Scan the library folders and import the result. Safe to re-run: only new or changed issues are scanned.
//
//   php bin/scan.php                    every imprint with 'scan' => true (the default)
//   php bin/scan.php planet             just these imprints, by code
//   php bin/scan.php planet --only=1,2  just these issues
//   --force       scan again even when nothing has changed
//   --no-model    skip the Ollama second pass
//   --no-import   leave the site's database alone
//   -v            say what happens to each issue
//
// Run it as the web server's user, so the files it writes are readable by the site.

namespace ComicReader;

use ComicReader\Scan\Scanner;

require dirname(__DIR__) . '/src/bootstrap.php';

$config = boot();
$lock = fopen($config->data . '/scan.lock', 'c'); // two scans at once would write the same index files
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another scan is running.\n");
    exit(1);
}
$options = getopt('v', ['force', 'only:', 'no-model', 'no-import'], $rest);
$codes = array_slice($argv, $rest);
$log = static fn(string $m) => print("$m\n");
$only = isset($options['only']) ? array_map('intval', explode(',', (string) $options['only'])) : null;

$imprints = [];
foreach ($codes ?: array_keys(array_filter($config->imprints, fn(Imprint $i) => $i->scan)) as $code) {
    $imprints[] = $config->imprint($code) ?? exit("No imprint '$code' in the config file.\n");
}

$failed = false;
foreach ($imprints as $imprint) {
    $started = microtime(true);
    $scanner = Scanner::fromConfig($config, $imprint, !isset($options['no-model']), isset($options['v']) ? $log : null);
    try {
        $result = $scanner->run(isset($options['force']), $only);
    } catch (\RuntimeException $e) {
        fwrite(STDERR, "{$imprint->code}: {$e->getMessage()}\n");
        $failed = true;
        continue;
    }
    printf("%s: %d scanned, %d unchanged, %d errors in %.0fs; %d issues to review\n", $imprint->code,
        $result['scanned'], $result['unchanged'], count($result['errors']), microtime(true) - $started, $result['review']);
    foreach ($result['errors'] as $e) {
        fwrite(STDERR, "  $e\n");
    }
    $failed = $failed || $result['errors'];
}

if (!isset($options['no-import'])) {
    $result = (new Importer(Db::open($config)))->run($config, isset($options['v']) ? $log : null);
    printf("import: %d imported, %d unchanged, %d errors\n", $result['imported'], $result['skipped'], count($result['errors']));
    foreach ($result['errors'] as $e) {
        fwrite(STDERR, "  $e\n");
    }
    $failed = $failed || $result['errors'];
}
exit($failed ? 1 : 0);
