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
    /** @var list<Source> */
    private array $sources;

    public function __construct(Source $first, Source ...$more)
    {
        $this->sources = [$first, ...$more];
    }

    public function stories(int $number): ?array
    {
        $stories = null;
        foreach ($this->sources as $source) {
            $more = $source->stories($number);
            if ($more === null) {
                continue;
            }
            if ($stories === null) {
                $stories = $more;
                continue;
            }
            foreach ($more as $extra) {
                $at = array_find_key($stories, fn(Story $s) => self::same($s, $extra));
                if ($at === null) {
                    $stories[] = self::with($extra, ['optional' => true]);
                } elseif ($stories[$at]->pages === null && $extra->pages !== null) {
                    $stories[$at] = self::with($stories[$at], ['pages' => $extra->pages]);
                }
            }
        }
        return $stories;
    }

    /** The same story told by two sources: matching titles, or the same series when one has no title. */
    private static function same(Story $a, Story $b): bool
    {
        $close = static function (string $x, string $y): bool {
            [$x, $y] = [Features::norm($x), Features::norm($y)];
            similar_text($x, $y, $percent);
            return $x !== '' && ($x === $y || $percent >= 85);
        };
        return $a->title !== '' && $b->title !== '' ? $close($a->title, $b->title) : $close($a->series, $b->series);
    }

    private static function with(Story $s, array $changes): Story
    {
        return Story::fromArray($changes + $s->toArray());
    }
}
