<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Contents\Story;

/**
 * Measures each page of an issue from its OCR words and file name: the evidence the segmenter weighs.
 * The word lists are English and tuned on newsstand comics; extend them for other languages or eras.
 */
final class Features
{
    public const string END = '/NEXT\W*(WEEK|ISSUE|MONTH|TIME|EPISODE)|\bTHE\W*END\b|CONTINUED|TO\W*BE\W*CONT|CONCLUDES|FINAL\W*PART|NEXT\W*:/u';
    public const string CREDITS = '/SCRIPT|WRITTEN\W*BY|WRITER|\bSTORY\W*(BY|:)|\bART\W*(BY|:)|ARTIST|PENCIL|LETTER(S|ING|ER)\b'
        . '|COLOU?R(S|IST|ING)?\W*(BY|:)|\bINKS?\b|EDITOR\W*:/u';
    public const string EDITORIAL = '/SUBSCRIB|ON\W*SALE|COMPETITION|\bWIN\W+(A|AN|ONE)\b|FREE\W*GIFT|WWW\.|\.COM\b|NEWSAGENT|NEWSSTAND|PIN\W*UP'
        . '|PRINTED|PUBLISHED|POSTCODE|ZIP\W*CODE|ADDRESS|[£$¢]\s*\d|\bORDER\b|SPECIAL\W*OFFER|AVAILABLE|PRICE|DEAR\W*EDITOR'
        . '|LETTERS?\W*PAGE|CLOSING\W*DATE|COUPON|MAIL\W*TODAY|SEND\W*(NO\W*)?MONEY|\bONLY\W*[£$\d]|\d+\s*PAGES\b/u';
    public const string PROMO = '/NEXT\W*ISSUE|COMING\W*SOON|ON\W*SALE|NEW\W*FROM|AVAILABLE/u';
    public const string SCANNER_NAME = '/(^|[^a-z])(tag|tagpage|scan(ner|ned|s)?|z{1,3}_|zz|ripp?ed|team|logo|credits?page|info)([^a-z]|$)/';
    /** Words in file names that say nothing about the story. */
    private const array NAME_STOP = ['page', 'pages', 'front', 'back', 'cover', 'inside', 'scan', 'digital', 'jpg', 'jpeg',
        'png', 'the', 'issue', 'img', 'image', 'vol'];
    /** Words in story names too common to count as evidence. */
    public const array STORY_STOP = ['the', 'and', 'of', 'a', 'in', 'on', 'to', 'for', 'book', 'part', 'chapter',
        'episode', 'with', 'from'];

    /**
     * @param list<Page> $pages
     * @param list<Story> $stories expected stories, in print order
     * @param array<string, list<string>> $titleWords series code => words its checked title pages show (Learned)
     */
    public static function measure(array $pages, array $stories, array $titleWords = []): void
    {
        $tokens = array_map(fn(Story $s) => self::storyTokens($s) + array_fill_keys($titleWords[$s->seriesCode()] ?? [], 3), $stories);
        $creators = [];
        foreach ($stories as $s) {
            foreach ($s->creators as $c) {
                if (strlen($n = self::norm($c)) >= 5) {
                    $creators[strtoupper($n)] = true;
                }
            }
        }
        $furniture = self::furniture($pages);
        $stems = array_map(fn(Page $p) => strtolower(pathinfo($p->name, PATHINFO_FILENAME)), $pages);
        $half = count($pages) / 2;
        // A tag word in most file names ("scan by ...") is the release's naming, not a tag page.
        $releaseNaming = count(array_filter($stems, fn(string $s) => (bool) preg_match(self::SCANNER_NAME, $s))) > $half;
        // Likewise a word in most file names is the release's naming, not a story hint.
        $counts = [];
        foreach ($stems as $s) {
            preg_match_all('/[a-z]{3,}/', $s, $m);
            foreach (array_unique($m[0]) as $w) {
                $counts[$w] = ($counts[$w] ?? 0) + 1;
            }
        }
        $naming = array_keys(array_filter($counts, fn(int $n) => $n > $half));
        $heights = array_map(fn(Page $p) => $p->height, $pages);
        sort($heights);
        $median = $heights[intdiv(count($heights), 2)] ?? 1;
        // A small page is a tag image only as an outlier: an issue scanned at two sizes has many "small" pages.
        $isSmall = fn(Page $p) => max($p->width, $p->height) < 0.55 * $median && max($p->width, $p->height) < 900;
        $fewSmall = count(array_filter($pages, $isSmall)) <= 3;

        foreach ($pages as $k => $p) {
            $text = $p->text();
            $good = array_values(array_filter($p->words, fn(Word $w) => $w->confidence >= 60 && preg_match('/[A-Za-z]{2}/', $w->text)));
            $letters = (string) preg_replace('/[^A-Za-z]/', '', implode('', array_map(fn(Word $w) => $w->text, $good)));
            $p->wordCount = count($good);
            $p->lowerCase = round(strlen($letters) ? strlen((string) preg_replace('/[^a-z]/', '', $letters)) / strlen($letters) : 0, 2);
            $p->end = (bool) preg_match(self::END, $p->text(0.84));
            $p->credits = self::distinct(self::CREDITS, $text, 5);
            $p->credits += self::creatorBox($p, $creators);
            // Editorial words, not in a publisher's small print at the foot of a story page. A lone "£" is OCR noise in
            // speech balloons, "win" is dialogue: so a price and "win a" only.
            $p->editorial = self::distinct(self::EDITORIAL, $p->text(null, 0.9), 6);
            $p->editorialBody = self::distinct(self::EDITORIAL, $p->text(null, 0.84), 6);
            $p->promo = (bool) preg_match(self::PROMO, $text);

            preg_match_all('/[A-Z0-9]{3,}/', $text, $m);
            $seen = array_diff(array_unique($m[0]), $furniture);
            preg_match_all('/[A-Z0-9]{3,}/', $p->text(null, 0.30), $m);
            $top = array_diff(array_unique($m[0]), $furniture);
            $p->match = [];
            foreach ($tokens as $storyTokens) {
                $score = 0;
                foreach ($storyTokens as $t => $weight) {
                    $hit = in_array($t, $seen, true)
                        || (strlen($t) >= 6 && array_any($seen, fn(string $x) => strlen($x) >= 5 && self::close($t, $x)));
                    if ($hit) {
                        $score += $weight + (in_array($t, $top, true) ? 2 : 0);
                    }
                }
                $p->match[] = min($score, 8);
            }

            $words = preg_split('/[\s_\-.#()\[\]]+/', pathinfo($p->name, PATHINFO_FILENAME)) ?: [];
            $p->hint = implode(' ', array_filter($words, fn(string $t) => preg_match("/^[A-Za-z][A-Za-z'&!]{2,}$/", $t)
                && !in_array(strtolower($t), self::NAME_STOP, true) && !in_array(strtolower($t), $naming, true)));
            $p->hintMatch = array_map(fn(Story $s) => $p->hint !== '' && self::hintMatches($p->hint, $s), $stories);
            $p->nonStory = $p->unreadable !== null ? 0.0 : self::nonStoryScore($p, $text);
            $p->small = $fewSmall && $isSmall($p);
            $p->scannerName = (bool) preg_match(self::SCANNER_NAME, $stems[$k]) && !$releaseNaming && !in_array(true, $p->hintMatch, true);
        }
    }

    /** Above 0 leans advert or editorial, below 0 leans story. */
    private static function nonStoryScore(Page $p, string $text): float
    {
        $score = min($p->editorial, 4) * 0.9;
        if ($p->lowerCase > 0.45 && $p->wordCount > 60) {
            $score += 2.5; // prose: a letters page, text story or advert copy
        } elseif ($p->lowerCase > 0.35 && $p->wordCount > 30) {
            $score += 1.0;
        }
        // Comic pages almost never pass ~200 words, whatever credit word or end marker they hold.
        $prose = $p->wordCount > 250 || ($p->wordCount > 150 && $p->lowerCase > 0.45);
        if (($p->credits || $p->end || array_any($p->match, fn(int $m) => $m >= 4)) && !$prose) {
            $score -= 2.0;
        }
        if ($prose) {
            $score = max($score, 3.0);
        }
        if ($p->wordCount < 6) {
            $score += 0.8; // a pin-up, splash or picture advert with little text
        }
        if (preg_match('/NEXT\W*ISSUE/', $p->text(null, 0.30)) && !$p->credits) {
            $score += 2.0; // a next-issue teaser
        }
        if ($p->hint !== '') {
            $score -= in_array(true, $p->hintMatch, true) ? 2.0 : 0.0;
            if (preg_match('/advert|\bad\b|ads|letters|pin.?up|poster|contents|editorial/i', $p->hint)) {
                $score += 4;
            }
        }
        if ($p->seenAd !== null) {
            $score = max($score, 3.0); // it looks just like an advert people marked nearby
        }
        return round($score, 2);
    }

    /** Two or more known creator names in the same quarter of the page read as a credit box. */
    private static function creatorBox(Page $p, array $creators): int
    {
        if (!$creators) {
            return 0;
        }
        $bands = [];
        foreach ($p->words as $w) {
            $t = strtoupper(self::norm($w->text));
            if (isset($creators[$t])) {
                $bands[(int) ($w->y * 4)][$t] = true;
            }
        }
        $most = max(array_map('count', $bands ?: [[]]));
        return $most >= 2 ? $most : 0;
    }

    /** Words on most pages of an issue are page furniture (running heads, footers), not evidence for a story. */
    private static function furniture(array $pages): array
    {
        if (count($pages) < 8) {
            return [];
        }
        $df = [];
        foreach ($pages as $p) {
            preg_match_all('/[A-Z0-9]{3,}/', $p->text(), $m);
            foreach (array_unique($m[0]) as $w) {
                $df[$w] = ($df[$w] ?? 0) + 1;
            }
        }
        return array_keys(array_filter($df, fn(int $n) => $n > 0.6 * count($pages)));
    }

    /** @return array<string, int> word => weight: series words weigh more than title words and creators */
    private static function storyTokens(Story $s): array
    {
        $tokens = [];
        preg_match_all('/[a-z0-9]{3,}/', strtolower($s->series), $m);
        foreach ($m[0] as $w) {
            if (!in_array($w, self::STORY_STOP, true)) {
                $tokens[strtoupper($w)] = 3;
            }
        }
        preg_match_all('/[a-z0-9]{4,}/', strtolower($s->title), $m);
        foreach ($m[0] as $w) {
            if (!in_array($w, self::STORY_STOP, true)) {
                $tokens[strtoupper($w)] ??= 2;
            }
        }
        foreach ($s->creators as $c) {
            $tokens[strtoupper(self::norm($c))] ??= 2;
        }
        return $tokens;
    }

    public static function hintMatches(string $hint, Story $s): bool
    {
        $h = self::norm($hint);
        if (strlen($h) < 3) {
            return false;
        }
        foreach ([$s->series, $s->title] as $name) {
            $n = self::norm($name);
            if ($n === '') {
                continue;
            }
            similar_text($h, $n, $percent);
            if (str_contains($n, $h) || str_contains($h, $n) || $percent >= 70) {
                return true;
            }
            preg_match_all('/[a-z]{4,}/', strtolower($name), $m);
            if ($m[0] && str_contains($h, end($m[0]))) {
                return true;
            }
        }
        return false;
    }

    public static function norm(string $s): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($s));
    }

    /** Near-identical words: OCR misreads a letter or two. */
    public static function close(string $a, string $b): bool
    {
        if (abs(strlen($a) - strlen($b)) > max(strlen($a), strlen($b)) * 0.3) {
            return false;
        }
        similar_text($a, $b, $percent);
        return $percent > 84;
    }

    /** How many different matches of $pattern, telling them apart by their first $chars characters. */
    private static function distinct(string $pattern, string $text, int $chars): int
    {
        preg_match_all($pattern, $text, $m);
        return count(array_unique(array_map(fn(string $s) => substr($s, 0, $chars), $m[0])));
    }
}
