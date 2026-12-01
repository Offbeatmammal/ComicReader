<?php

declare(strict_types=1);

namespace ComicReader\Scan;

/** Reads the words on a page image (the first pass). Tesseract is the one in use; tests use a fake. */
interface TextReader
{
    /** @return list<Word> */
    public function read(string $imagePath, bool $spread): array;
}
