<?php

declare(strict_types=1);

namespace ComicReader\Scan;

/** One page of an issue while it is being scanned: what was read from it and, once classified, where it belongs. */
final class Page
{
    // Features (Features::measure())
    public int $wordCount = 0;        // confident words with letters in them
    public float $lowerCase = 0.0;    // share of lower-case letters: comic lettering is capitals, prose is not
    public bool $end = false;         // "the end", "next issue", "continued" at the foot of the page
    public int $credits = 0;          // credit-box evidence: "script", "art by", creator names
    public int $editorial = 0;        // advert and editorial words
    public int $editorialBody = 0;    // the same above the footer (the publisher's small print is not an advert)
    public bool $promo = false;       // "next issue", "coming soon", "on sale"
    public float $nonStory = 0.0;     // rough score: above 0 leans advert or editorial, below 0 leans story
    public bool $small = false;       // an outlier small image: a scanner's tag page
    public bool $scannerName = false; // a file name like "scan by ..." or "tag.jpg"
    public bool $tagImage = false;    // looks just like a scan group's credit page someone marked (Learned::isTag())
    /** @var array{0: int, 1: int}|null [issue number, page] of an advert people marked nearby it looks just like */
    public ?array $seenAd = null;     // (Learned::seenAd())
    public string $hint = '';         // story words from the file name ("Iron Man 03 - page 2.jpg")
    /** @var list<int> evidence per expected story, 0-8 */
    public array $match = [];
    /** @var list<bool> per expected story: does the file name hint at it */
    public array $hintMatch = [];

    // Classification (Segmenter)
    public ?string $kind = null;
    public ?int $story = null;        // index into the issue's expected stories, null for an unknown story
    public ?int $group = null;        // which story run of this issue the page is in
    public ?int $halfOf = null;       // a spread scanned again as two pages: this is one half of that spread
    public ?int $pair = null;         // a spread scanned only as two halves: this left half's right half (Scanner)

    /** @param list<Word> $words */
    public function __construct(
        public readonly int $index,
        public readonly string $name,
        public readonly int $width,
        public readonly int $height,
        public readonly bool $spread,
        public array $words = [],
        public ?string $unreadable = null,
    ) {}

    /** Pages a spread counts as. */
    public function length(): int
    {
        return $this->spread || $this->pair !== null ? 2 : 1;
    }

    public function text(?float $from = null, ?float $to = null): string
    {
        $words = array_filter($this->words, fn(Word $w) => ($from === null || $w->y >= $from) && ($to === null || $w->y < $to));
        return strtoupper(implode(' ', array_map(fn(Word $w) => $w->text, $words)));
    }
}
