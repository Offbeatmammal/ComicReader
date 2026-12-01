<?php

declare(strict_types=1);

// Import the scanner's index files for every imprint in the config file, without scanning. Safe to re-run;
// manual edits are kept. bin/scan.php imports too: this is for after copying index files from elsewhere.
//   php bin/import.php [-v]

namespace ComicReader;

require dirname(__DIR__) . '/src/bootstrap.php';

$config = boot();
$verbose = in_array('-v', $argv, true);
$started = microtime(true);
$result = (new Importer(Db::open($config)))->run($config, $verbose ? static fn(string $m) => print("$m\n") : null);
printf("%d imported, %d unchanged, %d errors in %.1fs\n",
    $result['imported'], $result['skipped'], count($result['errors']), microtime(true) - $started);
foreach ($result['errors'] as $e) {
    fwrite(STDERR, "  $e\n");
}
exit($result['errors'] ? 1 : 0);
