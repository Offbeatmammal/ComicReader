<?php

declare(strict_types=1);

namespace ComicReader\Contents;

/**
 * Contents from one JSON file: an object keyed by issue number, each a list of stories.
 *
 *     {"1": [{"series": "Star Patrol", "title": "The Lost Moon", "part": 1, "pages": 8}, ...], "2": [...]}
 *
 * Story fields are those of Story::fromArray().
 */
final class JsonFile implements Source
{
    /** @var array<int, list<Story>>|null */
    private ?array $issues = null;

    public function __construct(private readonly string $path) {}

    public function stories(int $number): ?array
    {
        $this->issues ??= $this->load();
        return $this->issues[$number] ?? null;
    }

    /** @return array<int, list<Story>> */
    private function load(): array
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            throw new \RuntimeException("Cannot read contents file {$this->path}");
        }
        $issues = [];
        foreach (json_decode($raw, true, flags: JSON_THROW_ON_ERROR) as $number => $stories) {
            $issues[(int) $number] = array_map(Story::fromArray(...), $stories);
        }
        return $issues;
    }
}
