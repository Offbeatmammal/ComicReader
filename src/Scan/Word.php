<?php

declare(strict_types=1);

namespace ComicReader\Scan;

/** One word read from a page, with its position as a fraction of the page height and width. */
final readonly class Word
{
    public function __construct(
        public string $text,
        public float $y,
        public float $x,
        public int $confidence,
    ) {}

    /** @param array{0: string, 1: float, 2: float, 3: int} $a the compact form kept in the OCR cache */
    public static function fromArray(array $a): self
    {
        return new self((string) $a[0], (float) $a[1], (float) $a[2], (int) $a[3]);
    }

    public function toArray(): array
    {
        return [$this->text, $this->y, $this->x, $this->confidence];
    }
}
