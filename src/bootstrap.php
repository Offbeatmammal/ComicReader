<?php

declare(strict_types=1);

namespace ComicReader;

// ComicReader\Foo\Bar is src/Foo/Bar.php; ComicReader\Plugins\Baz is plugins/Baz.php.
spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = str_starts_with($path, 'Plugins/') ? dirname(__DIR__) . '/plugins/' . substr($path, 8) . '.php' : __DIR__ . "/$path.php";
    if (is_file($file)) {
        require $file;
    }
});

/** HTML-escape for templates. */
function h(string|int|float|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Lazy thumbnail <img> sized from the page's own dimensions. Spreads render double width.
 * @param array{id: int|string, spread?: int|string, w?: ?int, h?: ?int} $page
 */
function thumb(array $page, string $alt): string
{
    $w = empty($page['spread']) ? 120 : 240;
    $ratio = (!empty($page['w']) && !empty($page['h'])) ? $page['h'] / $page['w'] : 1.4;
    return sprintf('<img src="/img/thumb/%d" width="%d" height="%d" alt="%s" loading="lazy" decoding="async"%s>',
        $page['id'], $w, (int) round($w * $ratio), h($alt), empty($page['spread']) ? '' : ' class="spread"');
}

/** "213" for one issue, "200–221" for a run, each number shown the imprint's way (Numbering). */
function span(int|string $from, int|string|null $to = null, string $label = ''): string
{
    $a = Numbering::format($label, $from);
    return $to === null || $to === '' || (int) $to === (int) $from ? $a : $a . '–' . Numbering::format($label, $to);
}

/** "Issue 213", "Vol 3.12". */
/** A time in words, the same everywhere: "1 minute", "12 minutes", from 90 minutes "1.5 hours". */
function minutes(int $m): string
{
    return $m >= 90 ? round($m / 60, 1) . ' hours' : ($m === 1 ? '1 minute' : "$m minutes");
}

function issueName(string $label, int|string $number): string
{
    return $label . ' ' . Numbering::format($label, $number);
}

/** "213, 214" or "3.12, 3.13": a list of issue numbers shown the imprint's way. */
function issueList(string $label, array $numbers): string
{
    return implode(', ', array_map(fn($n) => Numbering::format($label, $n), $numbers));
}

/** "Issue 213" for one issue, "Issues 200–221" for a run; '' when unknown. */
function numbers(string $label, int|string|null $from, int|string|null $to = null): string
{
    if ($from === null || $from === '') {
        return '';
    }
    return ($to === null || $to === '' || (int) $to === (int) $from ? $label : "{$label}s") . ' ' . span($from, $to, $label);
}

/** Load config and set up logging. Shared by the web front controller and the CLI scripts. */
function boot(): Config
{
    $config = Config::load(getenv('CR_CONFIG') ?: dirname(__DIR__) . '/config.php');
    date_default_timezone_set($config->timezone);   // for times shown on the site
    foreach ($config->imprints as $imprint) {
        Numbering::register($imprint->numberLabel, $imprint->numbering);
    }
    $logDir = $config->data . '/log';
    if (!is_dir($logDir)) {
        mkdir($logDir, 0775, true);
    }
    ini_set('display_errors', PHP_SAPI === 'cli' ? '1' : '0');
    ini_set('log_errors', '1');
    ini_set('error_log', $logDir . '/app.log');
    return $config;
}
