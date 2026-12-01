<?php

declare(strict_types=1);

namespace ComicReader\Contents;

/**
 * One story (or one episode of a serial) expected in one issue, as a contents source describes it.
 * Only the series is required. The rest helps the scanner find the story and the site show what is missing.
 */
final readonly class Story
{
    /**
     * @param string|null $code     short stable key for the series; made from the series name when null
     * @param string      $title    the story's title; '' for a series whose episodes have no story titles
     * @param int|null    $part     episode number of this story in this issue
     * @param int|null    $pages    pages this episode fills in this issue
     * @param int|null    $first    first issue number the story runs in
     * @param int|null    $last     last issue number the story runs in
     * @param int|null    $episodes episodes the whole story has
     * @param list<int>   $skip     issue numbers between first and last that the story skips
     * @param list<string> $creators names to look for in credit boxes
     * @param string|null $source   web address of the record this came from, credited on the issue page
     * @param bool        $optional placed if found, but not flagged as missing if not (a second source's extras)
     */
    public function __construct(
        public string $series,
        public string $title = '',
        public ?string $code = null,
        public ?int $part = null,
        public ?int $pages = null,
        public ?int $first = null,
        public ?int $last = null,
        public ?int $episodes = null,
        public array $skip = [],
        public array $creators = [],
        public ?string $source = null,
        public bool $optional = false,
    ) {
        if (trim($series) === '') {
            throw new \InvalidArgumentException('A story needs a series name.');
        }
    }

    /** The key the series is filed under: the source's own code, or one made from the name. */
    public function seriesCode(): string
    {
        return $this->code ?? self::codeFor($this->series);
    }

    public static function codeFor(string $name): string
    {
        return strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]+/', '', $name), 0, 16));
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $int = static fn(mixed $v): ?int => is_numeric($v) ? (int) $v : null;
        $list = static fn(mixed $v): array => is_array($v) ? array_values($v)
            : array_values(array_filter(array_map('trim', explode(';', (string) $v)), 'strlen'));
        return new self(
            series: trim((string) ($row['series'] ?? '')),
            title: trim((string) ($row['title'] ?? '')),
            code: isset($row['code']) && $row['code'] !== '' ? (string) $row['code'] : null,
            part: $int($row['part'] ?? null),
            pages: $int($row['pages'] ?? null),
            first: $int($row['first'] ?? null),
            last: $int($row['last'] ?? null),
            episodes: $int($row['episodes'] ?? null),
            skip: array_map('intval', $list($row['skip'] ?? [])),
            creators: array_map('strval', $list($row['creators'] ?? [])),
            source: isset($row['source']) && $row['source'] !== '' ? (string) $row['source'] : null,
            optional: (bool) ($row['optional'] ?? false),
        );
    }

    /** The shape written to the scanner's index files and read back by the importer. */
    public function toArray(): array
    {
        return ['code' => $this->seriesCode(), 'series' => $this->series, 'title' => $this->title, 'part' => $this->part,
            'pages' => $this->pages, 'first' => $this->first, 'last' => $this->last, 'episodes' => $this->episodes,
            'skip' => $this->skip, 'creators' => $this->creators, 'source' => $this->source,
            'optional' => $this->optional];
    }
}
