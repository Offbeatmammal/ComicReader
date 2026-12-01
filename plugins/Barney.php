<?php

declare(strict_types=1);

namespace ComicReader\Plugins;

use ComicReader\Contents\Source;
use ComicReader\Contents\Story;

/**
 * Example plug-in: contents from Barney, the fan-run database of 2000 AD (www.2000ad.org), for 2000 AD progs.
 *
 * It reads prog profile pages you have saved yourself, one per prog, named by number (0213.html or 213.html), and
 * does not fetch anything. Barney gives each story's whole run (progs, episodes, total pages); this works out the
 * episode number and the expected pages for the prog asked about.
 *
 *     'contents' => new ComicReader\Plugins\Barney('/srv/comics/barney'),
 *
 * Use it as a model for other databases: implement Source, return Story objects, and keep parsing forgiving.
 */
final class Barney implements Source
{
    /** Prose features listed like strips; they have no strip pages to find. */
    private const array PROSE = ['INTERVIE', 'NONFIC'];

    public function __construct(private readonly string $folder) {}

    public function stories(int $number): ?array
    {
        foreach ([sprintf('%04d', $number), (string) $number] as $name) {
            $html = @file_get_contents("{$this->folder}/$name.html");
            if ($html !== false) {
                return $this->parse($html, $number);
            }
        }
        return null;
    }

    /** @return list<Story>|null */
    public function parse(string $html, int $number): ?array
    {
        $at = strpos($html, 'CONTENTS');
        if ($at === false) {
            return null;
        }
        $section = preg_split('/printer friendly|Click\s*(<a[^>]*>)?\s*HERE\s*(<\/a>)?\s*for a/', substr($html, $at))[0];
        $stories = [];
        preg_match_all('/<h2>\s*<a[^>]*choice=([^"\'&>]+)[^>]*>(.*?)<\/a>\s*<\/h2>(.*?)(?=<h2>|$)/s', $section, $series, PREG_SET_ORDER);
        foreach ($series as [, $code, $name, $body]) {
            $code = strtoupper($code);
            if (in_array($code, self::PROSE, true)) {
                continue;
            }
            preg_match_all('/<p>(.*?)<\/p>/s', $body, $paragraphs);
            foreach ($paragraphs[1] as $p) {
                $p = preg_split('/<b>\s*Reprinted\s*<\/b>/', $p)[0];
                if (preg_match('/^\s*<b>(.*?)<\/b>(.*)/s', $p, $m)) {
                    $story = $this->story($code, self::text($name), self::text($m[1]), self::text($m[2]), $number);
                    if ($story !== null) {
                        $stories[] = $story;
                    }
                }
            }
        }
        return $stories ?: null;
    }

    /** One story from its run line: "6 episodes (Progs 200 to 221) 93 pages", then credits and notes. */
    private function story(string $code, string $series, string $title, string $rest, int $number): ?Story
    {
        if (!preg_match('/(\d+)\s+episodes?\s*\(Progs?\s*(\d+)(?:\s*to\s*(\d+))?\)\s*(?:(\d+)\s*pages?)?/', $rest, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $episodes = (int) $m[1][0];
        $first = (int) $m[2][0];
        $last = ($m[3][0] ?? '') !== '' ? (int) $m[3][0] : $first;
        $total = isset($m[4]) && $m[4][0] !== '' ? (int) $m[4][0] : null;
        $skip = [];
        preg_match_all('/Not in Progs? ([\d,\s and]+)/', $rest, $gaps);
        foreach ($gaps[1] as $list) {
            preg_match_all('/\d+/', $list, $n);
            $skip = [...$skip, ...array_map('intval', $n[0])];
        }
        $run = array_values(array_diff(range($first, $last), $skip));
        $at = array_search($number, $run, true);
        $part = $at !== false && count($run) === $episodes ? $at + 1 : null;
        // "first episode double": the opening episode is twice the length of the others
        $double = $episodes > 1 && preg_match('/first episode double/i', $rest);
        $pages = $total === null ? null
            : (int) round($double ? $total / ($episodes + 1) * ($part === 1 ? 2 : 1) : $total / max($episodes, 1));
        $creators = [];
        preg_match_all('/(Script|Artist|Art|Letters|Colours?|Inks)\s*:\s*([^\n]*)/', substr($rest, (int) $m[0][1]), $credits);
        foreach ($credits[2] as $line) {
            preg_match_all("/[A-Z][A-Za-z'\-]{3,}/", $line, $names);
            $creators = [...$creators, ...array_filter($names[0], fn(string $w) => !in_array(strtolower($w), ['unknown', 'studio', 'with', 'from', 'page'], true))];
        }
        return new Story($series, $title, $code, $part, $pages, $first, $last, $episodes, array_values(array_unique($skip)),
            array_values(array_unique($creators)));
    }

    /**
     * Plain text from an HTML fragment. Some pages were saved as UTF-8 read as Latin-1 (once or twice over), which
     * turns "Sláine" into "SlÃ¡ine": undo that, so names match what is printed on the page.
     */
    private static function text(string $fragment): string
    {
        $s = (string) preg_replace('/<br\s*\/?>/i', "\n", $fragment);
        $s = trim(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        for ($i = 0; $i < 3 && preg_match('/[ÃÂ][\x{80}-\x{BF}]/u', $s); $i++) {
            $fixed = mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
            if (!mb_check_encoding($fixed, 'UTF-8')) {
                break;
            }
            $s = $fixed;
        }
        return (string) preg_replace(['/[ \t]+/', '/ *\n\s*/'], [' ', "\n"], $s);
    }
}
