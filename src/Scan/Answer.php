<?php

declare(strict_types=1);

namespace ComicReader\Scan;

/** What the model said about one page. Models drift from the asked-for JSON, so reading it is forgiving. */
final readonly class Answer
{
    public const array KINDS = ['story', 'cover', 'ad', 'editorial', 'text', 'pinup'];

    public function __construct(
        public string $kind,
        public bool $startsStory = false,
        public string $series = '',
        public string $title = '',
        public string $part = '',
    ) {}

    public static function fromArray(array $a): self
    {
        $kind = strtolower(trim((string) ($a['kind'] ?? '')));
        $kind = match ($kind) {
            'advert', 'advertisement', 'ads' => 'ad',
            'letters', 'contents', 'news' => 'editorial',
            'prose', 'article' => 'text',
            'pin-up', 'poster' => 'pinup',
            default => in_array($kind, self::KINDS, true) ? $kind : 'story',
        };
        $text = static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '';
        $series = $text($a['series'] ?? '');
        // a title as people write it: no trailing episode number or colon ("Star Patrol: 01", "Night Watch 05", "Book Two:"),
        // and not the series name again
        $title = trim((string) preg_replace('/\s*:\s*\d{1,2}$|\s+0\d$|\s*[-–:]?\s+[Pp]art\s+\d{1,2}$|\s*:$/u', '', $text($a['title'] ?? '')));
        if (mb_strtolower($title) === mb_strtolower($series)) {
            $title = '';
        }
        return new self($kind, filter_var($a['starts_story'] ?? false, FILTER_VALIDATE_BOOLEAN),
            $series, $title, $text($a['part'] ?? ''));
    }

    public function toArray(): array
    {
        return ['kind' => $this->kind, 'starts_story' => $this->startsStory, 'series' => $this->series,
            'title' => $this->title, 'part' => $this->part];
    }

    public function isStory(): bool
    {
        return $this->kind === 'story';
    }

    /** The name it read, for a new story: the series, else the title. */
    public function name(): string
    {
        return $this->series !== '' ? $this->series : $this->title;
    }
}
