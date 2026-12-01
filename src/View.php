<?php

declare(strict_types=1);

namespace ComicReader;

final class View
{
    /** @var array<string, mixed> available to every template: the signed-in 'user' and the 'csrf' token */
    private static array $shared = ['user' => null, 'csrf' => '', 'canEdit' => false, 'passwords' => true, 'flash' => null, 'reviewCount' => 0];

    public static function share(array $vars): void
    {
        self::$shared = $vars + self::$shared;
    }

    /**
     * Render templates/{name}.php inside templates/layout.php.
     * @param array<string, mixed> $vars
     * @param list<array{0: string, 1: ?string}> $crumbs [label, href] after "Library"; the last one is the current page
     */
    public static function render(string $name, string $title, array $crumbs = [], array $vars = []): string
    {
        $content = self::capture($name, $vars);
        return self::capture('layout', ['title' => $title, 'crumbs' => $crumbs, 'content' => $content,
            'bodyClass' => $vars['bodyClass'] ?? '']);
    }

    /** A hidden CSRF field for a POST form. */
    public static function csrfField(): string
    {
        return '<input type="hidden" name="csrf" value="' . h(self::$shared['csrf']) . '">';
    }

    private static function capture(string $__template, array $__vars): string
    {
        extract($__vars + self::$shared, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . "/templates/$__template.php";
        return (string) ob_get_clean();
    }
}
