<?php

declare(strict_types=1);

namespace ComicReader;

require dirname(__DIR__) . '/src/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// PHP's built-in dev server: let it serve real files from public/.
if (PHP_SAPI === 'cli-server' && $path !== '/' && is_file(__DIR__ . $path)) {
    return false;
}

$config = boot();
(new App($config, Db::open($config)))->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
