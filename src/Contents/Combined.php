<?php

declare(strict_types=1);

namespace ComicReader\Contents;

use ComicReader\Scan\Features;

/**
 * Two or more contents sources as one: the first is trusted, the others fill its gaps. A story the first lists takes
 * its page count from a later source when it has none; a story only a later source lists is added as optional, so it
 * is placed if found but never flagged as missing. For example, a fan database with whole runs plus the Grand Comics
 * Database for page counts and the reprints the fan database leaves out:
 *
 *     'contents' => new Combined(new Plugins\Barney('/srv/barney'), new Gcd(1234, '/var/lib/comicreader/gcd')),
 */
final readonly class Combined implements Source
{
    private const array NUMBERS = ['zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5',
        'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9', 'ten' => '10', 'eleven' => '11', 'twelve' => '12',
        'ii' => '2', 'iii' => '3', 'iv' => '4', 'v' => '5', 'vi' => '6', 'vii' => '7', 'viii' => '8', 'ix' => '9', 'x' => '10'];

    /** Words too common in story names to say two are the same one. */
    private const array COMMON = ['judge', 'chapter', 'prologue', 'episode', 'story', 'stories', 'special', 'tales',
        'return', 'final', 'comics', 'adventures', 'presents'];

    /** @var list<Source> */
    private array $sources;

    public function __construct(Source $first, Source ...$more)
    {
        $this->sources = [$first, ...$more];
    }

    public function stories(int $number): ?array
    {
        $stories = $first = null;
        foreach ($this->sources as $source) {
            $more = $source->stories($number);
            if ($more === null) {
                continue;
            }
            if ($stories === null) {
                $stories = $first = $more;
                continue;
            }
            $found = array_map(fn(Story $extra) => array_find_key($stories, fn(Story $s) => self::same($s, $extra)), $more);
            foreach ($more as $k => $extra) {
                $at = $found[$k];
                $like = array_keys(array_filter($first, fn(Story $s) => self::close($s->series, $extra->series)
                    || array_intersect(self::words($s->series, $s->title), self::words($extra->series, $extra->title))));
                if ($at === null && array_diff($like, $found)) {
                    // the first source has this story under another name ("Nemesis" for "Nemesis the Warlock", "Bill
                    // Savage" for "Savage"): a second entry would take its pages
                    continue;
                }
                if ($at === null && ($twin = array_find_key($stories, fn(Story $s) => $s->optional
                        && self::close($s->series, $extra->series) && self::close($s->title, $extra->title))) !== null) {
                    // parts of one story the first source doesn't list ("Part 4" to "Part 6" of a reprint): one entry
                    $stories[$twin] = self::with($stories[$twin], ['pages' => ($stories[$twin]->pages ?? 0) + ($extra->pages ?? 0) ?: null]);
                } elseif ($at === null) {
                    // also a second story of a series the first source lists, once that story has its own match: a
                    // reprint beside this month's episode
                    $stories[] = self::with($extra, ['optional' => true]);
                } elseif ($stories[$at]->pages === null && $extra->pages !== null) {
                    $stories[$at] = self::with($stories[$at], ['pages' => $extra->pages]);
                }
            }
        }
        return $stories;
    }

    /**
     * The same story told by two sources: matching titles, or the same series when one has no title. A source may
     * name a story by its own title where the other files it under a series ("Disaster 1990" in "Invasion").
     */
    private static function same(Story $a, Story $b): bool
    {
        return ($a->title !== '' && $b->title !== '' ? self::close($a->title, $b->title) : self::close($a->series, $b->series))
            || self::close($a->title, $b->series) || self::close($a->series, $b->title);
    }

    /** Names that differ only in spelling, punctuation or how numbers are written ("Zero, Book II" and "0 Book 2"). */
    private static function close(string $x, string $y): bool
    {
        $loose = static fn(string $s): string => Features::norm((string) preg_replace_callback('/[a-z]+/i',
            fn(array $m) => self::NUMBERS[strtolower($m[0])] ?? $m[0], $s));
        [$x, $y] = [$loose($x), $loose($y)];
        similar_text($x, $y, $percent);
        return $x !== '' && $y !== '' && ($x === $y || $percent >= 85);
    }

    /** Words of five letters or more that could tell one story from another ("nemesis", "savage"). */
    private static function words(string ...$names): array
    {
        preg_match_all('/[a-z]{5,}/', strtolower(implode(' ', $names)), $m);
        return array_values(array_diff(array_unique($m[0]), self::COMMON));
    }

    private static function with(Story $s, array $changes): Story
    {
        return Story::fromArray($changes + $s->toArray());
    }
}
