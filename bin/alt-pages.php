<?php

declare(strict_types=1);

// Match pages to better copies in other editions (AltPages): run by bin/nightly.php after the scan, as the web user.

namespace ComicReader;

require dirname(__DIR__) . '/src/bootstrap.php';

$config = boot();
$reprints = array_keys(array_filter($config->imprints, fn(Imprint $i) => $i->reprints));
$n = (new AltPages(Db::open($config), new Images($config), $reprints))->rebuild();
echo "better copies: $n pages\n";
