<?php

declare(strict_types=1);

namespace ComicReader;

/**
 * New-password rules. The form shows them as a list that turns from red to
 * green as each is met (public/password.js); the server checks them again on submit.
 */
final class Password
{
    public const int MIN_LENGTH = 8;
    public const string SYMBOLS = '!@#$%^&*()_+-=[]{};\'\\:"|<>?,./`~';
    public const array RULES = [
        'length' => 'At least ' . self::MIN_LENGTH . ' characters',
        'lower'  => 'A small letter',
        'upper'  => 'A capital letter',
        'digit'  => 'A number',
        'symbol' => 'A symbol, like ! or #',
    ];

    /** @return list<string> the RULES keys the password does not meet yet; [] when it meets them all */
    public static function unmet(string $pw): array
    {
        $met = [
            'length' => mb_strlen($pw) >= self::MIN_LENGTH,
            'lower'  => (bool) preg_match('/[a-z]/', $pw),
            'upper'  => (bool) preg_match('/[A-Z]/', $pw),
            'digit'  => (bool) preg_match('/[0-9]/', $pw),
            'symbol' => strpbrk($pw, self::SYMBOLS) !== false,
        ];
        return array_keys(array_filter($met, fn(bool $ok) => !$ok));
    }

    /** "Still needed: a number and a symbol, like ! or #." or '' when every rule is met. */
    public static function needs(array $unmet): string
    {
        $items = array_map(fn(string $k) => lcfirst(self::RULES[$k]), $unmet);
        if (!$items) {
            return '';
        }
        $last = array_pop($items);
        return 'Still needed: ' . ($items ? implode(', ', $items) . ' and ' : '') . $last . '.';
    }
}
