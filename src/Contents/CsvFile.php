<?php

declare(strict_types=1);

namespace ComicReader\Contents;

/**
 * Contents from a CSV file with a header row, one row per story per issue, in printed order:
 *
 *     issue,series,title,part,pages,creators
 *     1,Star Patrol,The Lost Moon,1,8,Ann Example;Bob Example
 *
 * Only "issue" and "series" are required. Other columns are Story fields; lists are separated with ";".
 */
final class CsvFile implements Source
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
        $file = new \SplFileObject($this->path);
        $file->setFlags(\SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY | \SplFileObject::READ_AHEAD);
        $header = null;
        $issues = [];
        foreach ($file as $line => $cells) {
            if ($header === null) {
                $header = array_map(fn(string $c) => strtolower(trim($c, " \t\u{FEFF}")), $cells);
                continue;
            }
            $row = array_combine($header, array_pad($cells, count($header), ''));
            if (!is_numeric($row['issue'] ?? null)) {
                throw new \RuntimeException("{$this->path} line " . ($line + 1) . ': no issue number');
            }
            $issues[(int) $row['issue']][] = Story::fromArray($row);
        }
        return $issues;
    }
}
