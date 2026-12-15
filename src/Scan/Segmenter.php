<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Contents\Story;

/**
 * Splits an issue's pages into stories.
 *
 * With a contents list, a dynamic programme tries every way of cutting the pages into runs, each run either one of
 * the expected stories or an unknown one, and keeps the best-scoring cut: credit boxes and title words mark starts,
 * "the end" and "next issue" mark ends, and runs close to a story's expected length score higher. Pages may also be
 * left out as adverts or editorial. Without a contents list the same search runs with unknown stories only.
 *
 * Flags put an issue in the review queue; notes are kept for reference. The flag texts are read by Review::kindOf().
 */
final class Segmenter
{
    private const int BEAM = 512;           // best partial cuts kept per page; exact for up to 9 expected stories
    private const float DEFAULT_LENGTH = 6.0;
    private const float SINGLE_RUN_PROSE = 2.5;
    // Model answers the cut obeys rather than weighs: a page read as story, a story page read as an advert, a start
    // naming another expected story, and a cover read in an issue's last two pages (its back cover). Covers, pin-ups
    // and editorial elsewhere are only weighed: a story's title splash reads as either.
    private const float TRUST = 25.0;
    private const float LOGO_START = 3.0;   // start evidence of a logo (as a series name in the title area)

    /** @var list<Page> pages still to place, in order */
    private array $items = [];
    /** @var list<array{episode: ?int, pages: float, estimated: bool}> */
    private array $expected = [];
    private array $start = [];
    private array $strong = [];
    /** @var list<float> start evidence from a logo (Logos::hits()), per item */
    private array $logoStart = [];
    private array $end = [];
    private bool $trust = true;
    /** @var list<int> pages counted (Page::length()) before each item: a run's length is a difference */
    private array $lengthSum = [];
    /** @var list<list<int>> per expected story, its match evidence summed before each item */
    private array $matchSum = [];
    /** @var list<list<int>> per expected story, items before each one whose file name hints at it */
    private array $namedSum = [];
    /** @var list<int> items before each one whose file name hints at any expected story */
    private array $hintedSum = [];

    /** @var array<int, ?string> per item with a model answer: the series code of the expected story it starts */
    private array $readStart = [];
    /** @var array<int, true> pages a panel story's run held, now non-story (placePanels) */
    private array $sunk = [];

    /**
     * @param list<Page> $pages already measured (Features::measure())
     * @param list<Story> $stories expected stories in print order; [] when there is no contents list
     * @param array<int, Answer> $reads the vision model's answers by page index (Reviewer::answers()), which outweigh
     *                                  what OCR found: a page read as the start of an expected story starts it
     */
    public function __construct(
        private readonly array $pages,
        private readonly array $stories,
        private readonly int $number,
        private readonly array $reads = [],
        /** @var array<int, int> story index => its last checked episode's length, for a story with no page count */
        private readonly array $lengths = [],
        /** @var array<int, list<int>> story index => pages it may go on, best first: a panel printed on another page
         *  (the imprint's 'panel_stories'). The cut never gives it a page; it takes the first of these left free. */
        private readonly array $panels = [],
        /** @var array<int, string> page index => series code of a checked story whose logo the page shows: a start
         *  of that series there, or on the page before (a story can open with a splash page) */
        private readonly array $logos = [],
    ) {}

    /**
     * Every story page belongs to the one story: for runs where each issue is an episode of a single story.
     * Prose detection relies on capital-letter lettering, so for runs lettered in mixed case nothing is dropped.
     * @return array{groups: list<array>, flags: list<string>, notes: list<string>}
     */
    public function singleStory(): array
    {
        $lower = array_map(fn(Page $p) => $p->lowerCase, array_filter($this->pages, fn(Page $p) => $p->wordCount > 20));
        sort($lower);
        $caps = !$lower || $lower[intdiv(count($lower), 2)] < 0.2;
        $story = [];
        $live = false;
        foreach ($this->pages as $p) {
            $p->kind = match (true) {
                $p->small || $p->scannerName || $p->tagImage => 'scanner',
                !$live => 'cover',
                $caps && $p->nonStory >= self::SINGLE_RUN_PROSE && $p->unreadable === null => 'nonstory',
                default => 'story',
            };
            $live = $live || $p->kind !== 'scanner';
            if ($p->kind === 'story') {
                $p->story = 0;
                $p->group = 0;
                $story[] = $p->index;
            }
        }
        return ['groups' => $story ? [['pages' => $story, 'story' => 0, 'episode' => $this->number]] : [],
            'flags' => [], 'notes' => $caps ? [] : ['mixed-case lettering: adverts not detected']];
    }

    /** @return array{groups: list<array>, flags: list<string>, notes: list<string>} */
    public function segment(): array
    {
        foreach ($this->pages as $p) {
            // a repeated half is not a page of its own: its spread holds those pages, and it rides with it below
            $p->kind = $p->small || $p->scannerName || $p->tagImage ? 'scanner' : ($p->halfOf !== null ? 'half' : null);
            $p->story = $p->group = null;
        }
        $first = array_find($this->pages, fn(Page $p) => $p->kind === null);
        if ($first !== null && !in_array(true, $first->hintMatch, true)) {
            $first->kind = 'cover';
        }
        $this->items = array_values(array_filter($this->pages, fn(Page $p) => $p->kind === null));
        $this->expected = array_map($this->expectedFor(...), $this->stories);
        $this->evidence();

        // cut once weighing the answers and once obeying the trusted ones: what they moved is flagged (minor)
        $this->trust = false;
        $before = $this->search();
        $this->repair($before);
        $this->trust = true;
        foreach ($this->items as $p) {
            $p->kind = null;
        }
        $groups = $this->search();
        $taken = $this->repair($groups);
        $moved = $this->trustedChanges($this->cutOf($before), $this->cutOf($groups));
        $groups = $this->placePanels($groups);
        $result = $this->label($groups, $taken);
        $result['flags'] = [...$result['flags'], ...$moved];
        foreach ($this->pages as $p) {
            if ($p->halfOf !== null) {
                $spread = $this->pages[$p->halfOf];
                [$p->kind, $p->story, $p->group] = [$spread->kind, $spread->story, $spread->group];
            }
        }
        return $result;
    }

    /** What an answer the cut obeys says of a page: 'story', 'ad' (an advert), 'back' (a back cover) or null. */
    private function trusted(Page $p): ?string
    {
        $read = $this->trust ? ($this->reads[$p->index] ?? null) : null;
        return match (true) {
            $read === null => null,
            $read->kind === 'story' => 'story',
            $read->kind === 'ad' => 'ad',
            $read->kind === 'cover' && $p->index >= count($this->pages) - 2 => 'back',
            default => null,
        };
    }

    /** @return array<int, ?string> page index => series code of its run ('' for an unknown story), absent if left out */
    private function cutOf(array $groups): array
    {
        $cut = [];
        foreach ($groups as $g) {
            foreach ($g['pages'] as $i) {
                $cut[$i] = $g['story'] === null ? '' : $this->stories[$g['story']]->seriesCode();
            }
        }
        return $cut;
    }

    /** @return list<string> one flag per page the trusted answers moved to what the model read */
    private function trustedChanges(array $before, array $after): array
    {
        $flags = [];
        foreach ($this->items as $k => $p) {
            $read = $this->reads[$p->index] ?? null;
            [$was, $is] = [$before[$p->index] ?? null, $after[$p->index] ?? null];
            if ($read === null || $was === $is) {
                continue;
            }
            $trusted = $this->trusted($p);
            $what = match (true) {
                $trusted === 'ad' && $was !== null && $is === null => 'an advert',
                $trusted === 'back' && $was !== null && $is === null => 'a back cover',
                $read->isStory() && $was === null && $is !== null => 'a story page',
                ($this->readStart[$k] ?? null) !== null && $is === $this->readStart[$k] => 'the start of ' . $is,
                default => null,
            };
            if ($what !== null) {
                $flags[] = "page {$p->index} set from the model's read as $what";
            }
        }
        return $flags;
    }

    /** Episode number and expected page count of a story in this issue. */
    private function expectedFor(Story $s): array
    {
        $episode = $s->part;
        if ($episode === null && $s->first !== null && $s->last !== null) {
            $run = array_values(array_diff(range($s->first, $s->last), $s->skip));
            $at = array_search($this->number, $run, true);
            $episode = $at !== false && ($s->episodes === null || $s->episodes === count($run)) ? $at + 1 : null;
        }
        if ($s->pages !== null) {
            return ['episode' => $episode, 'pages' => (float) $s->pages, 'estimated' => false];
        }
        $k = array_search($s, $this->stories, true);
        if ($k !== false && isset($this->lengths[$k])) { // as long as its last checked episode: still an estimate
            return ['episode' => $episode, 'pages' => (float) $this->lengths[$k], 'estimated' => true];
        }
        $known = array_filter(array_map(fn(Story $o) => $o->pages, $this->stories));
        sort($known);
        return ['episode' => $episode, 'pages' => (float) ($known[intdiv(count($known), 2)] ?? self::DEFAULT_LENGTH), 'estimated' => true];
    }

    /** Start and end evidence per page. */
    private function evidence(): void
    {
        $this->applyReads();
        foreach ($this->items as $k => $p) {
            $score = $strong = 0.0;
            if ($p->credits) {
                $score += 1.5 + min($p->credits, 3) * 0.3; // credit boxes are not always on the first page
            }
            if ($p->hint !== '' && in_array(true, $p->hintMatch, true) && ($k === 0 || Features::norm($this->items[$k - 1]->hint) !== Features::norm($p->hint))) {
                $strong += 3.0;
            }
            if ($p->spread) {
                $score += 0.5;
            }
            $logo = $this->logos[$p->index] ?? null;
            $this->logoStart[$k] = 0.0;
            foreach ($logo === null ? [] : $this->stories as $story) {
                if ($story->seriesCode() === $logo) {
                    $this->logoStart[$k] = self::LOGO_START;
                }
            }
            $strong += $this->logoStart[$k];
            $read = $this->reads[$p->index] ?? null;
            if ($read?->startsStory && ($this->readStart[$k] ?? null) !== null) {
                $strong += 4.0;
            } elseif ($read?->startsStory && $read->isStory()) {
                $score = max($score, 1.5); // a start naming no expected story: as good as a credit box, no more
            } elseif ($read?->isStory()) {
                $score = 0.0; // read as more of a story: a credit word in a caption is not a start
            }
            $this->start[$k] = $score + $strong;
            $this->strong[$k] = $strong;
            $this->end[$k] = $p->end ? 3.0 : 0.0;
        }
    }

    /** The expected story a read story start names, when exactly one is (several may share a code: episodes of one). */
    private function readCode(Answer $read): ?string
    {
        $named = $read->startsStory && $read->name() !== '' ? array_values(array_unique(array_map(
            fn(int $s) => $this->stories[$s]->seriesCode(),
            array_keys(array_filter($this->stories, fn(Story $s) => Reviewer::sameStory($read, $s)))))) : [];
        return count($named) === 1 ? $named[0] : null;
    }

    /** The model's answers become page evidence: its kind of page, and which expected story a start names. */
    private function applyReads(): void
    {
        foreach ($this->items as $k => $p) {
            $read = $this->reads[$p->index] ?? null;
            if ($read === null) {
                continue;
            }
            $code = $this->readCode($read);
            $this->readStart[$k] = $code;
            if (in_array($read->kind, ['ad', 'editorial', 'text'], true)) {
                $p->nonStory = max($p->nonStory, 3.0);
            } elseif ($read->isStory() || $code !== null) { // a title splash may be read as a cover or pin-up
                $p->nonStory = min($p->nonStory, -1.0);
            }
            if ($code !== null) {
                $p->match = array_map(fn(Story $s) => $s->seriesCode() === $code ? 8 : 0, $this->stories);
            }
        }
    }

    /** @return list<array{pages: list<int>, story: ?int}> the best cut, as runs of page indexes */
    private function search(): array
    {
        $n = count($this->items);
        $maxLength = max([14, ...array_map(fn(array $x) => (int) $x['pages'] + 3, array_filter($this->expected, fn(array $x) => !$x['estimated']))]);
        $this->sums();
        $best = array_fill(0, $n + 1, []);
        $best[0][0] = [0.0, null];
        for ($i = 0; $i < $n; $i++) {
            if (count($best[$i]) > self::BEAM) {
                uasort($best[$i], fn(array $a, array $b) => $b[0] <=> $a[0]);
                $best[$i] = array_slice($best[$i], 0, self::BEAM, true);
            }
            $page = $this->items[$i];
            $hinted = in_array(true, $page->hintMatch, true) ? 4.0 : 0.0;
            $trusted = $this->trusted($page) === 'story' ? self::TRUST : 0.0;
            // every run starting here, scored once: [end, story, its mask bit, score]
            $runs = [];
            for ($k = $i + 1; $k <= min($n, $i + $maxLength); $k++) {
                foreach ([null, ...array_keys($this->stories)] as $story) {
                    $runs[] = [$k, $story, $story === null ? 0 : 1 << $story, $this->runScore($i, $k, $story)];
                }
            }
            foreach ($best[$i] as $mask => [$score]) {
                // leave page i out as non-story
                $v = $score + $page->nonStory - 1.2 - $hinted - $trusted;
                if ($v > ($best[$i + 1][$mask][0] ?? -INF)) {
                    $best[$i + 1][$mask] = [$v, [$i, $mask, null, false]];
                }
                foreach ($runs as [$k, $story, $bit, $run]) {
                    if ($mask & $bit) {
                        continue;
                    }
                    $v = $score + $run;
                    if ($v > ($best[$k][$mask | $bit][0] ?? -INF)) {
                        $best[$k][$mask | $bit] = [$v, [$i, $mask, $story, true]];
                    }
                }
            }
        }
        $mask = array_key_first($best[$n]) ?? 0;
        foreach ($best[$n] as $m => [$score]) {
            if ($score > $best[$n][$mask][0]) {
                $mask = $m;
            }
        }
        $groups = [];
        for ($k = $n; $k > 0;) {
            [$i, $prev, $story, $isRun] = $best[$k][$mask][1];
            if ($isRun) {
                $groups[] = ['pages' => array_map(fn(Page $p) => $p->index, array_slice($this->items, $i, $k - $i)), 'story' => $story];
            } else {
                $this->items[$i]->kind = 'nonstory';
            }
            [$k, $mask] = [$i, $prev];
        }
        return array_reverse($groups);
    }

    /** Running totals over the items, so a run's length and story evidence are differences, not sums. */
    private function sums(): void
    {
        $this->lengthSum = $this->hintedSum = [0];
        $this->matchSum = $this->namedSum = array_fill(0, count($this->stories), [0]);
        foreach ($this->items as $t => $p) {
            $this->lengthSum[] = $this->lengthSum[$t] + $p->length();
            $this->hintedSum[] = $this->hintedSum[$t] + (in_array(true, $p->hintMatch, true) ? 1 : 0);
            foreach (array_keys($this->stories) as $s) {
                $logo = ($this->logos[$p->index] ?? null) === $this->stories[$s]->seriesCode() ? 6 : 0; // as a read start
                $this->matchSum[$s][] = $this->matchSum[$s][$t] + max($p->match[$s], $logo);
                $this->namedSum[$s][] = $this->namedSum[$s][$t] + ($p->hintMatch[$s] ? 1 : 0);
            }
        }
    }

    /** What a story's score loses for being $length pages long. */
    private function lengthOff(int $story, float $length): float
    {
        $diff = abs($length - $this->expected[$story]['pages']);
        return ($this->expected[$story]['estimated'] ? 0.5 : 1.0) * (max($diff - 0.5, 0) + 0.8 * max($diff - 2, 0));
    }

    /** How good pages items[j..k-1] are as one story (an expected one, or null for an unknown one). */
    private function runScore(int $j, int $k, ?int $story): float
    {
        $run = array_slice($this->items, $j, $k - $j);
        $length = $this->lengthSum[$k] - $this->lengthSum[$j];
        $score = $this->start[$j] + $this->end[$k - 1];
        $read = $this->reads[$run[0]->index] ?? null;
        if ($read?->isStory() && !$read->startsStory) {
            $score -= 3.0; // the model saw this page carry on a story
        }
        $starts = $this->readStart[$j] ?? null;
        if ($starts !== null && ($story === null || $this->stories[$story]->seriesCode() !== $starts)) {
            $score -= $this->trust ? self::TRUST : 6.0; // it starts another expected story
        }
        if ($this->trust) {
            foreach ($run as $t => $p) {
                if (in_array($this->trusted($p), ['ad', 'back'], true) || $t > 0 && ($this->readStart[$j + $t] ?? null) !== null) {
                    $score -= self::TRUST;
                }
            }
        }
        if ($j === 0 || $this->end[$j - 1] > 0) {
            $score += 1.5;
        }
        for ($t = $j + 1; $t < $k; $t++) { // a logo on the run's second page is no sign of another story
            $score -= 1.2 * ($this->strong[$t] - ($t === $j + 1 ? $this->logoStart[$t] : 0.0)) + 0.35 * ($this->start[$t] - $this->strong[$t]);
        }
        for ($t = $j; $t < $k - 1; $t++) {
            $score -= 1.2 * $this->end[$t];
        }
        foreach ($run as $p) {
            $score -= $p->nonStory > 0 ? 0.9 * $p->nonStory : 0.4 * $p->nonStory; // story-like pages add a little
        }
        if ($story === null) {
            $score -= $this->stories ? 5.0 : 1.0;
            if (!$this->start[$j] && !$this->end[$k - 1]) {
                $score -= 2.0; // an unknown story should still look like a story
            }
            return $score;
        }
        $own = $this->matchSum[$story][$k] - $this->matchSum[$story][$j];
        $other = 0;
        foreach (array_keys($this->stories) as $o) {
            if ($o !== $story) {
                $other = max($other, $this->matchSum[$o][$k] - $this->matchSum[$o][$j]);
            }
        }
        $score += 0.6 * $own - 0.3 * $other;
        $named = $this->namedSum[$story][$k] - $this->namedSum[$story][$j];
        $foreign = $this->hintedSum[$k] - $this->hintedSum[$j] - $named; // pages hinting only at other stories
        $score += ($named ? 3.0 : 0.0) + 1.5 * $named - 5.0 * $foreign;
        return $score - $this->lengthOff($story, $length) + 6.0;
    }

    /**
     * Trim prose pages (letters, text features) glued to either end of a story longer than expected, then let a story
     * at least a page short take back a left-out neighbour that looks like a comic page.
     * @return array<int, list<int>> group => pages taken back (each is flagged: some are adverts)
     */
    private function repair(array &$groups): array
    {
        $byIndex = [];
        foreach ($this->pages as $p) {
            $byIndex[$p->index] = $p;
        }
        $length = fn(array $g) => array_sum(array_map(fn(int $i) => $byIndex[$i]->length(), $g['pages']));
        $prose = fn(Page $p) => $p->lowerCase >= 0.8 && $p->wordCount >= 100;
        foreach ($groups as &$g) {
            if ($g['story'] === null) {
                continue;
            }
            while (count($g['pages']) > 1 && $length($g) > $this->expected[$g['story']]['pages'] + 0.5) {
                if ($prose($byIndex[$g['pages'][0]])) {
                    $byIndex[array_shift($g['pages'])]->kind = 'nonstory';
                } elseif ($prose($byIndex[end($g['pages'])])) {
                    $byIndex[array_pop($g['pages'])]->kind = 'nonstory';
                } else {
                    break;
                }
            }
        }
        unset($g);

        $order = array_map(fn(Page $p) => $p->index, $this->items);
        $position = array_flip($order);
        $used = array_fill_keys(array_merge(...array_column($groups, 'pages') ?: [[]]), true);
        $comic = fn(Page $p) => !$p->editorialBody && !$p->promo && $p->lowerCase < 0.3 && $p->wordCount < 200
            && !$p->small && !$p->scannerName && !$p->tagImage && !in_array(true, $p->hintMatch, true);
        $taken = [];
        foreach ($groups as $gi => &$g) {
            if ($g['story'] === null || $this->expected[$g['story']]['estimated']) {
                continue;
            }
            $target = $this->expected[$g['story']]['pages'];
            foreach ([1, -1] as $side) { // the page after first: a story's last page is the one usually lost
                $have = $length($g);
                $edge = $side === 1 ? end($g['pages']) : $g['pages'][0];
                $candidate = $order[$position[$edge] + $side] ?? null;
                if ($have > $target - 1 || $candidate === null || isset($used[$candidate]) || !$comic($byIndex[$candidate])
                    || in_array($this->trusted($byIndex[$candidate]), ['ad', 'back'], true)
                    || abs($have + $byIndex[$candidate]->length() - $target) >= abs($have - $target)) {
                    continue;
                }
                if ($side === 1) {
                    $g['pages'][] = $candidate;
                } else {
                    array_unshift($g['pages'], $candidate);
                }
                $used[$candidate] = true;
                $taken[$gi][] = $candidate;
            }
        }
        return $taken;
    }

    /**
     * Each panel story on the first of its pages that no other story has; none, and it is left out. The search still
     * cuts a panel story as a run, so the pages it soaks up (previews, house ads) don't go to the stories beside it or
     * come out as unknown stories. Those pages leave the run as non-story, unflagged.
     */
    private function placePanels(array $groups): array
    {
        foreach ($groups as $gi => $g) {
            if ($g['story'] !== null && isset($this->panels[$g['story']])) {
                foreach ($g['pages'] as $i) {
                    $this->sunk[$i] = true;
                    array_find($this->items, fn(Page $p) => $p->index === $i)->kind = 'nonstory';
                }
                unset($groups[$gi]);
            }
        }
        $taken = array_fill_keys(array_merge(...array_column($groups, 'pages') ?: [[]]), true);
        $live = array_fill_keys(array_map(fn(Page $p) => $p->index, $this->items), true);
        foreach ($this->panels as $story => $candidates) {
            $page = array_find($candidates, fn(int $i) => isset($live[$i]) && !isset($taken[$i]));
            if ($page !== null) {
                $taken[$page] = true;
                $groups[] = ['pages' => [$page], 'story' => $story, 'panel' => true];
            }
        }
        usort($groups, fn(array $a, array $b) => $a['pages'][0] <=> $b['pages'][0]);
        return $groups;
    }

    /** Mark pages with their story, and say what looks wrong. */
    private function label(array $groups, array $taken): array
    {
        $byIndex = [];
        foreach ($this->pages as $p) {
            $byIndex[$p->index] = $p;
        }
        $position = array_flip(array_map(fn(Page $p) => $p->index, $this->items));
        $flags = $notes = [];
        foreach ($groups as $gi => &$g) {
            $s = $g['story'];
            foreach ($g['pages'] as $i) {
                $byIndex[$i]->kind = 'story';
                $byIndex[$i]->story = $s;
                $byIndex[$i]->group = $gi;
            }
            [$a, $b] = [$g['pages'][0], end($g['pages'])];
            [$ja, $jb] = [$position[$a], $position[$b]];
            $startEvidence = $this->start[$ja] > 0 || $ja === 0 || $this->end[$ja - 1] > 0;
            $endEvidence = $this->end[$jb] > 0 || ($this->start[$jb + 1] ?? 0) > 0;
            $length = array_sum(array_map(fn(int $i) => $byIndex[$i]->length(), $g['pages']));
            $g['episode'] = null;
            if ($g['panel'] ?? false) { // a panel on another page: no length or boundary to judge
                $g['episode'] = $this->expected[$s]['episode'];
                continue;
            }
            if ($s === null) {
                $flags[] = "unknown story at pages $a-$b";
            } else {
                $x = $this->expected[$s];
                $g['episode'] = $x['episode'];
                $diff = abs($length - $x['pages']);
                $message = sprintf('%s has %dp, expected ~%.0f', $this->stories[$s]->seriesCode(), $length, $x['pages']);
                if (!$x['estimated'] && $diff >= 2) {
                    $flags[] = $message;
                } elseif ($diff >= 1) {
                    $notes[] = $message;
                }
            }
            foreach ($taken[$gi] ?? [] as $i) {
                $flags[] = "page $i taken back into " . ($s === null ? 'a story' : $this->stories[$s]->seriesCode());
            }
            if (!$startEvidence && !$endEvidence) {
                $named = $s !== null && array_any($g['pages'], fn(int $i) => $byIndex[$i]->match[$s] > 0 || $byIndex[$i]->hintMatch[$s]);
                $off = $s !== null && !$this->expected[$s]['estimated'] && abs($length - $this->expected[$s]['pages']) >= 1;
                if ($s !== null && ($off || !$named)) {
                    $flags[] = "weak boundaries at pages $a-$b";
                } else {
                    $notes[] = "weak boundaries at pages $a-$b";
                }
            }
        }
        unset($g);

        $used = array_filter(array_column($groups, 'story'), fn(?int $s) => $s !== null);
        foreach ($this->stories as $e => $story) {
            if (!in_array($e, $used, true)) {
                if ($story->optional || isset($this->panels[$e])) {
                    $notes[] = "missing {$story->seriesCode()} ({$story->title})";
                } else {
                    $flags[] = "missing {$story->seriesCode()} ({$story->title})";
                }
            }
        }
        $isStory = fn(int $t) => ($this->items[$t] ?? null)?->kind === 'story';
        foreach ($this->items as $t => $p) {
            if ($p->kind === 'nonstory' && $p->nonStory < 0.5 && !isset($this->sunk[$p->index])) {
                $comic = !$p->editorial && $p->lowerCase < 0.3 && $p->wordCount < 200;
                if ($comic && ($isStory($t - 1) || $isStory($t + 1))) {
                    $flags[] = "page {$p->index} dropped without evidence";
                } else {
                    $notes[] = "page {$p->index} dropped without evidence";
                }
            }
            if ($p->kind === 'story' && $p->nonStory >= 2.5 && ($p->story === null || !isset($this->panels[$p->story]))) {
                $edge = !$isStory($t - 1) || !$isStory($t + 1) || $this->items[$t - 1]->group !== $p->group
                    || $this->items[$t + 1]->group !== $p->group;
                if ($p->nonStory >= 3.5 && $edge) {
                    $flags[] = "page {$p->index} looks like non-story but kept";
                } else {
                    $notes[] = "page {$p->index} looks like non-story but kept";
                }
            }
        }
        // What the model read and the cut still disagrees with: reads outweigh the OCR but don't always win, and those
        // are the cuts a person should see. Pin-ups and covers are left out: a story's title splash reads as either.
        foreach ($this->items as $t => $p) {
            $read = $this->reads[$p->index] ?? null;
            if ($read === null) {
                continue;
            }
            $first = $p->kind === 'story' && !($isStory($t - 1) && $this->items[$t - 1]->group === $p->group);
            $code = $this->readStart[$t] ?? null;
            if (in_array($read->kind, ['ad', 'editorial', 'text'], true) && $p->kind === 'story'
                && ($p->story === null || !isset($this->panels[$p->story]))) {
                $flags[] = "page {$p->index} read as {$read->kind}, kept in a story";
            } elseif ($read->isStory() && $p->kind === 'nonstory' && !isset($this->sunk[$p->index])) {
                $flags[] = "page {$p->index} read as story, left out";
            } elseif ($code !== null && !($first && $p->story !== null && $this->stories[$p->story]->seriesCode() === $code)) {
                $flags[] = "page {$p->index} read as the start of $code";
            } elseif ($read->isStory() && !$read->startsStory && $first && $isStory($t - 1)) {
                $flags[] = "page {$p->index} read as more of the story before it";
            }
        }
        // A front cover that is also its story's first page (some comics open a story on the cover): the model read it
        // as a story start naming the story right after it, or naming none, and that story's first page was not read
        // as its start. It stays the cover and joins that story.
        $cover = array_find($this->pages, fn(Page $p) => $p->kind === 'cover');
        $read = $cover !== null ? ($this->reads[$cover->index] ?? null) : null;
        $next = $this->items[0] ?? null;
        if ($read !== null && $read->startsStory && $next !== null && $next->index === $cover->index + 1
            && $next->kind === 'story' && !(($this->reads[$next->index] ?? null)?->startsStory)) {
            $code = $next->story !== null ? $this->stories[$next->story]->seriesCode() : null;
            if (in_array($this->readCode($read), [null, $code], true)) {
                [$cover->story, $cover->group] = [$next->story, $next->group];
                $notes[] = 'the cover is the first page of ' . ($code ?? 'the story after it');
            }
        }
        return ['groups' => $groups, 'flags' => $flags, 'notes' => $notes];
    }
}
