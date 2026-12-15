<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Contents\Story;

/**
 * The second pass: shows a vision model the pages behind each flag and settles the flag when the answer is clear.
 * What it settles leaves the review queue; what it can't stays there, sometimes with a suggested story name for an
 * editor to accept on the issue's Check pages view. Answers are cached, so a re-scan asks only about new pages.
 *
 * If the model can't be reached, the flags it hadn't got to stay as they are, for a later scan to try again.
 *
 * The prompt is a text file (prompts/page.txt, or the one set in config.php) with {{stories}} where the
 * issue's expected contents go.
 */
final class Reviewer
{
    /** @var array<int, Page> */
    private array $byIndex = [];
    /** @var array<string, array> */
    private array $cache = [];
    private string $prompt = '';
    private int $asked = 0;
    private bool $relabelled = false;
    /** The model could not be reached: the scanner then scans the issue again next time. */
    public private(set) bool $stopped = false;

    public function __construct(
        private readonly PageJudge $judge,
        private readonly string $template,
        private readonly string $cacheFile,
    ) {}

    /**
     * @param list<Page> $pages
     * @param list<Story> $stories
     * @param array{groups: list<array>, flags: list<string>, notes: list<string>} $result from the Segmenter, updated here
     * @return list<string> suggestion lines ("4-9 = Series : Title") for Review::suggestions()
     */
    public function review(array $pages, array $stories, array &$result, string $imageDir): array
    {
        foreach ($pages as $p) {
            $this->byIndex[$p->index] = $p;
        }
        $this->cache = is_file($this->cacheFile) ? (json_decode((string) file_get_contents($this->cacheFile), true) ?: []) : [];
        $this->prompt = str_replace('{{stories}}', self::describe($stories), $this->template);
        $suggestions = [];
        $left = [];
        foreach ($result['flags'] as $flag) {
            $settled = false;
            if (!$this->stopped) {
                try {
                    $settled = $this->settle($flag, $stories, $result['groups'], $imageDir, $suggestions);
                } catch (\RuntimeException | \JsonException $e) { // the model down, or a request it could not encode
                    $this->stopped = true;
                    $result['notes'][] = "second pass stopped: {$e->getMessage()}";
                }
            }
            if ($settled) {
                $result['notes'][] = "$flag: settled by {$this->judge->model()}";
            } else {
                $left[] = $flag;
            }
        }
        // a story the scan missed is no longer missing once the model has found it
        $found = array_filter(array_column($result['groups'], 'story'), fn(?int $s) => $s !== null);
        $left = array_filter($left, fn(string $f) => !array_any($found,
            fn(int $s) => str_starts_with($f, "missing {$stories[$s]->seriesCode()} ")));
        if ($this->relabelled) {
            $left = [...array_filter($left, fn(string $f) => !preg_match('/^\S+ has \d+p, expected/', $f)),
                ...$this->lengthFlags($stories, $result['groups'])];
        }
        $result['flags'] = array_values($left);
        if ($this->asked) {
            $this->save();
        }
        return $suggestions;
    }

    /**
     * Read where every story run begins and ends, flagged or not: its first and last page, the page either side
     * (most cuts people fix had no flag near them), and the issue's last three pages. The answers go to the cache; answers() hands them to the
     * Segmenter, which flags what it cannot square with them. $every reads every page instead, for an issue still
     * flagged: where a read disagrees with the cut it is nearly always right about story pages, adverts and starts.
     * @param list<Page> $pages
     * @param list<Story> $stories
     * @param list<array{pages: list<int>}> $groups
     */
    public function edges(array $pages, array $stories, array $groups, string $imageDir, bool $every = false): void
    {
        foreach ($pages as $p) {
            $this->byIndex[$p->index] = $p;
        }
        $this->cache = is_file($this->cacheFile) ? (json_decode((string) file_get_contents($this->cacheFile), true) ?: []) : [];
        $this->prompt = str_replace('{{stories}}', self::describe($stories), $this->template);
        $want = $every ? array_keys($this->byIndex) : [];
        foreach ($every ? [] : $groups as $g) {
            [$a, $b] = [$g['pages'][0], end($g['pages'])];
            array_push($want, $a - 1, $a, $b, $b + 1);
        }
        if (!$every) { // and the last three pages: adverts and promos at the back are often cut into the last story
            array_push($want, ...array_slice(array_keys($this->byIndex), -3));
        }
        try {
            foreach (array_unique($want) as $i) {
                if (isset($this->byIndex[$i]) && $this->byIndex[$i]->unreadable === null) {
                    $this->ask($i, $imageDir);
                }
            }
        } catch (\RuntimeException | \JsonException) {
            $this->stopped = true;
        }
        if ($this->asked) {
            $this->save();
        }
    }

    /** Ask about the pages behind one flag. @return bool true when the answer settles it */
    private function settle(string $flag, array $stories, array &$groups, string $imageDir, array &$suggestions): bool
    {
        return match (1) {
            preg_match('/^unknown story at pages (\d+)-(\d+)$/', $flag, $m) => $this->unknown((int) $m[1], $stories, $groups, $imageDir, $suggestions),
            preg_match('/^page (\d+) dropped without evidence$/', $flag, $m) => $this->dropped((int) $m[1], $groups, $imageDir),
            preg_match('/^page (\d+) (looks like non-story but kept|taken back into .*)$/', $flag, $m) => $this->kept((int) $m[1], $groups, $imageDir),
            preg_match('/^weak boundaries at pages (\d+)-(\d+)$/', $flag, $m) => $this->relabel((int) $m[1], $stories, $groups, $imageDir)
                || $this->ask((int) $m[1], $imageDir)->startsStory,
            preg_match('/^(\S+) has \d+p, expected/', $flag, $m) => $this->relabelStory($m[1], $stories, $groups, $imageDir),
            default => false, // missing stories, unreadable pages: for a person
        };
    }

    /** A story the wrong length may be another story's pages: check the title at the start of its run. */
    private function relabelStory(string $code, array $stories, array &$groups, string $dir): bool
    {
        $gi = array_find_key($groups, fn(array $g) => $g['story'] !== null && $g['pages']
            && $stories[$g['story']]->seriesCode() === $code);
        if ($gi !== null) {
            $this->relabel($groups[$gi]['pages'][0], $stories, $groups, $dir);
        }
        return false; // lengths are checked again once every flag has been looked at (lengthFlags())
    }

    /**
     * The model reads a different expected story's title at the start of this run: the run takes that story, and the
     * run that had it (if any) takes this run's old one. Expected stories can be printed in any order.
     */
    private function relabel(int $first, array $stories, array &$groups, string $dir): bool
    {
        $gi = $this->byIndex[$first]->group;
        $current = $gi === null ? null : $groups[$gi]['story'];
        if ($current === null) {
            return false;
        }
        $answer = $this->ask($first, $dir);
        if ($answer->name() === '' || self::sameStory($answer, $stories[$current])) {
            return false;
        }
        $named = array_find_key($stories, fn(Story $s, int $k) => $k !== $current && self::sameStory($answer, $s));
        if ($named === null) {
            return false;
        }
        $other = array_find_key($groups, fn(array $g) => $g['story'] === $named);
        $this->label($groups, $gi, $named, $stories);
        if ($other !== null) {
            $this->label($groups, $other, $current, $stories);
        }
        $this->relabelled = true;
        return true;
    }

    private function label(array &$groups, int $gi, int $story, array $stories): void
    {
        $groups[$gi]['story'] = $story;
        $groups[$gi]['episode'] = $stories[$story]->part;
        foreach ($groups[$gi]['pages'] as $i) {
            $this->byIndex[$i]->story = $story;
        }
    }

    /** Length flags for every story, as the Segmenter words them, after runs have changed hands. */
    private function lengthFlags(array $stories, array $groups): array
    {
        $flags = [];
        foreach ($groups as $g) {
            $expected = $g['story'] === null ? null : $stories[$g['story']]->pages;
            $length = array_sum(array_map(fn(int $i) => $this->byIndex[$i]->length(), $g['pages']));
            if ($expected !== null && $g['pages'] && abs($length - $expected) >= 2) {
                $flags[] = sprintf('%s has %dp, expected ~%d', $stories[$g['story']]->seriesCode(), $length, $expected);
            }
        }
        return $flags;
    }

    /** An unknown run: a non-story feature, one of the expected stories under another name, or a new story. */
    private function unknown(int $first, array $stories, array &$groups, string $dir, array &$suggestions): bool
    {
        $gi = $this->byIndex[$first]->group;
        if ($gi === null) {
            return false;
        }
        $run = $groups[$gi]['pages'];
        $answer = $this->ask($first, $dir);
        if (!$answer->isStory() && count($run) <= 4
            && !array_any($run, fn(int $i) => $this->ask($i, $dir)->isStory())) {
            foreach ($run as $i) {
                $this->leave($i, $this->ask($i, $dir)->kind, $groups);
            }
            return true;
        }
        $used = array_filter(array_column($groups, 'story'), fn(?int $s) => $s !== null);
        $match = $answer->name() === '' ? null : array_find_key($stories,
            fn(Story $s, int $k) => !in_array($k, $used, true) && self::sameStory($answer, $s));
        if ($match !== null) {
            $groups[$gi]['story'] = $match;
            $groups[$gi]['episode'] = $stories[$match]->part;
            foreach ($run as $i) {
                $this->byIndex[$i]->story = $match;
            }
            return true;
        }
        if ($answer->name() === '') {
            return false;
        }
        if (!$stories) { // no contents list: the page itself is the only place the story is named
            $groups[$gi]['series'] = $answer->name();
            $groups[$gi]['title'] = $answer->series !== '' ? $answer->title : '';
            $groups[$gi]['guess'] = true;
            return true;
        }
        $suggestions[] = "// {$this->judge->model()} read a story that isn't in the contents list (unknown story)";
        $suggestions[] = sprintf('%d-%d = %s%s', $run[0], end($run), $answer->name(),
            $answer->series !== '' && $answer->title !== '' ? " : {$answer->title}" : '');
        return false;
    }

    /** A page left out of every story: if it is a story page, it joins the story beside it. */
    private function dropped(int $i, array &$groups, string $dir): bool
    {
        $answer = $this->ask($i, $dir);
        if (!$answer->isStory()) {
            $this->byIndex[$i]->kind = $answer->kind;
            return true;
        }
        $before = $this->byIndex[$i - 1] ?? null;
        $after = $this->byIndex[$i + 1] ?? null;
        $gi = $before?->group ?? $after?->group;
        if ($gi === null) {
            return false;
        }
        $groups[$gi]['pages'][] = $i;
        sort($groups[$gi]['pages']);
        $page = $this->byIndex[$i];
        [$page->kind, $page->group, $page->story] = ['story', $gi, $groups[$gi]['story']];
        return true;
    }

    /** A page kept in a story although it reads like an advert: the model decides. */
    private function kept(int $i, array &$groups, string $dir): bool
    {
        $answer = $this->ask($i, $dir);
        if (!$answer->isStory()) {
            $this->leave($i, $answer->kind, $groups);
        }
        return true;
    }

    private function leave(int $i, string $kind, array &$groups): void
    {
        $page = $this->byIndex[$i];
        if ($page->group !== null) {
            $groups[$page->group]['pages'] = array_values(array_diff($groups[$page->group]['pages'], [$i]));
        }
        [$page->kind, $page->group, $page->story] = [$kind === 'story' ? 'nonstory' : $kind, null, null];
    }

    /**
     * Every answer the model has given about this issue's pages, asked now or on an earlier scan: page index =>
     * Answer. The Segmenter takes them as evidence when it cuts the issue again.
     * @return array<int, Answer>
     */
    public function answers(): array
    {
        $prefix = sha1($this->judge->model() . "\n" . $this->prompt) . ':';
        $out = [];
        foreach ($this->byIndex as $i => $page) {
            if (isset($this->cache[$prefix . $page->name])) {
                $out[$i] = Answer::fromArray($this->cache[$prefix . $page->name]);
            }
        }
        return $out;
    }

    private function ask(int $i, string $dir): Answer
    {
        $page = $this->byIndex[$i];
        $key = sha1($this->judge->model() . "\n" . $this->prompt) . ':' . $page->name;
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = $this->judge->look("$dir/{$page->name}", $this->prompt)->toArray();
            $this->asked++;
        }
        return Answer::fromArray($this->cache[$key]);
    }

    private function save(): void
    {
        if (!is_dir(dirname($this->cacheFile))) {
            mkdir(dirname($this->cacheFile), 0775, true);
        }
        file_put_contents($this->cacheFile, json_encode($this->cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** The answer names this story: its series or title, allowing for a letter or two misread. */
    public static function sameStory(Answer $answer, Story $story): bool
    {
        foreach ([$answer->series, $answer->title] as $read) {
            $read = Features::norm($read);
            foreach ([$story->series, $story->title] as $known) {
                $known = Features::norm($known);
                if (strlen($read) < 4 || strlen($known) < 4) {
                    continue;
                }
                similar_text($read, $known, $percent);
                if (str_contains($read, $known) || str_contains($known, $read) || $percent >= 85) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param list<Story> $stories */
    private static function describe(array $stories): string
    {
        if (!$stories) {
            return 'No contents list is known for this issue.';
        }
        $lines = array_map(fn(Story $s) => '- ' . $s->series . ($s->title !== '' ? ": {$s->title}" : '')
            . ($s->part !== null ? " (part {$s->part})" : ''), $stories);
        return "This issue is expected to contain these stories, in this order:\n" . implode("\n", $lines);
    }
}
