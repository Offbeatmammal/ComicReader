<?php

declare(strict_types=1);

namespace ComicReader;

use ComicReader\Contents\Source;

/** One comic title: its library folder and the scanner's working folder for it, as set in config.php. */
final readonly class Imprint
{
    public function __construct(
        public string $code,
        public string $name,
        public string $numberLabel,
        public string $library,
        public string $index,
        public string $numbering = 'plain', // plain | volume (see Numbering)
        public string $stories = 'many',    // one: each issue is an episode of one story | many: an anthology
        public ?Source $contents = null,    // what each issue should contain, if known
        public bool $scan = true,           // scanned by bin/scan.php without naming it
        /** @var list<string> extra headings that mark the issue's own contents page (Scan\IssueList) */
        public array $listHeadings = [],
        /** @var list<string> series printed as a panel on another page, not a page of their own (Scan\Segmenter) */
        public array $panelStories = [],
        public bool $reprints = false,      // a collected edition: its bigger pages stand in for the same stories' elsewhere (AltPages)
    ) {}

    public function thumbPath(int $number, string $thumb): string
    {
        return sprintf('%s/thumbs/%04d/%s', $this->index, $number, basename($thumb));
    }
}
