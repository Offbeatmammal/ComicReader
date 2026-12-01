<?php

declare(strict_types=1);

namespace ComicReader\Contents;

/**
 * Where the scanner learns what an issue should contain. Set one per imprint in config.php ('contents').
 * Write your own for any other database or file format: see docs/plugins.md.
 */
interface Source
{
    /**
     * The stories in one issue, in the order they are printed.
     * @return list<Story>|null null when this source knows nothing about the issue
     */
    public function stories(int $number): ?array;
}
