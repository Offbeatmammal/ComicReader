<?php

declare(strict_types=1);

namespace ComicReader\Contents;

/**
 * Contents from the Grand Comics Database (www.comics.org), whose volunteers index comics story by story: each
 * issue's sequences in printed order, with feature, title, page count and credits.
 *
 * Set an imprint's 'gcd_series' to the series id (the number in https://www.comics.org/series/162/), and put an
 * account in 'gcd' in config.php: anonymous use is limited to 30 requests an hour, an account to 25 a minute and
 * 2,000 a day. Answers are cached under {data}/gcd, issues for good and series for a week, so each issue is fetched
 * once. The GCD's data is CC BY-SA 4.0: the issue page credits it wherever it is shown.
 */
final class Gcd implements Source
{
    private const string API = 'https://www.comics.org/api';
    private const int SERIES_DAYS = 7;
    private const float GAP = 2.5; // seconds between requests, inside the 25-a-minute limit

    private static float $lastRequest = 0.0;
    /** @var array<int, ?string>|null issue number => GCD issue id, read from the series once per instance */
    private ?array $issueIds = null;

    public function __construct(
        private readonly int $series,
        private readonly string $cacheDir,
        private readonly ?string $user = null,
        private readonly ?string $password = null,
    ) {}

    public function stories(int $number): ?array
    {
        if ($this->issueIds === null) {
            $series = $this->get("/series/{$this->series}/", "series-{$this->series}.json", self::SERIES_DAYS);
            $this->issueIds = [];
            foreach ($series['issue_descriptors'] ?? [] as $at => $d) {
                $n = self::numberOf((string) $d);
                if ($n !== null && !array_key_exists($n, $this->issueIds)) { // the first descriptor with a number names it
                    $this->issueIds[$n] = preg_match('#/issue/(\d+)/#', (string) ($series['active_issues'][$at] ?? ''), $m) ? $m[1] : null;
                }
            }
        }
        $id = $this->issueIds[$number] ?? null;
        if ($id === null) {
            return null;
        }
        $issue = $this->get("/issue/$id/", "issue-$id.json");
        $stories = [];
        foreach ($issue['story_set'] ?? [] as $s) {
            if (($s['type'] ?? '') !== 'comic story') {
                continue; // covers, adverts, text stories, pin-ups
            }
            $feature = self::clean($s['feature'] ?? '');
            $title = self::storyTitle($s['title'] ?? '');
            if ($feature === '' && $title === '') {
                continue;
            }
            $stories[] = new Story(
                series: Story::repair($feature !== '' ? $feature : $title),
                title: Story::repair($feature !== '' ? $title : ''),
                pages: is_numeric($s['page_count'] ?? null) && (float) $s['page_count'] > 0 ? (int) round((float) $s['page_count']) : null,
                creators: self::names([$s['script'] ?? '', $s['pencils'] ?? '', $s['inks'] ?? '']),
                source: "https://www.comics.org/issue/$id/",
            );
        }
        return $stories ?: null;
    }

    /**
     * The issue number in a GCD descriptor: "12", "01", "13th May 1978 (1)", "June 3rd 1978 [4]" (a number not printed
     * on the issue), "12 [Newsstand]".
     */
    public static function numberOf(string $descriptor): ?int
    {
        if (preg_match('/[(\[](\d+)[)\]]\s*$/', $descriptor, $m)
            || preg_match('/^\s*(\d+)\s*$/', (string) preg_replace('/\[[^]]*\]/', '', $descriptor), $m)) {
            return (int) $m[1];
        }
        return null;
    }

    /** People named in GCD credit fields: "Jo Bloggs (signed as JB) [as Ann Other]; ?" gives Jo Bloggs. */
    public static function names(array $credits): array
    {
        $names = [];
        foreach ($credits as $credit) {
            foreach (explode(';', (string) preg_replace('/\([^)]*\)|\[[^]]*\]/', '', $credit)) as $name) {
                $name = trim($name, " ?\t\n");
                if ($name !== '' && $name !== 'None') {
                    $names[] = $name;
                }
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * The story's title without its part: "Planet of the Damned [Chapter One]" and "Max Quirxx (Part 1)" are episodes
     * of Planet of the Damned and Max Quirxx, and the site keeps a story's episodes together by title.
     */
    public static function storyTitle(string $title): string
    {
        do {
            $before = $title;
            $title = (string) preg_replace('/\s*(\[[^]]*\]|\([^)]*\)|,?\s*\b(part|chapter|book|episode|prologue|epilogue)\b.*)$/i', '',
                self::clean($title));
        } while ($title !== $before);
        return $title;
    }

    private static function clean(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    /** One API answer, from the cache when it is fresh enough. */
    private function get(string $path, string $file, ?int $days = null): array
    {
        $cached = "{$this->cacheDir}/$file";
        if (is_file($cached) && ($days === null || filemtime($cached) > time() - $days * 86400)) {
            return json_decode((string) file_get_contents($cached), true) ?: [];
        }
        $wait = self::$lastRequest + self::GAP - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1e6));
        }
        self::$lastRequest = microtime(true);
        $headers = ['Accept: application/json', 'User-Agent: ComicReader'];
        if ($this->user !== null && $this->user !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode("{$this->user}:{$this->password}");
        }
        $body = @file_get_contents(self::API . $path . '?format=json', false, stream_context_create(['http' => [
            'header' => $headers, 'timeout' => 30, 'ignore_errors' => true]]));
        $status = (int) (preg_match('#^HTTP/\S+ (\d+)#', http_get_last_response_headers()[0] ?? '', $m) ? $m[1] : 0);
        if ($status === 404) {
            return [];
        }
        if ($body === false || $status !== 200) {
            // 429 means the hourly or daily limit is used up: the issue is scanned again on the next run
            throw new \RuntimeException("Grand Comics Database answered " . ($status ?: 'nothing') . " for $path");
        }
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0775, true);
        }
        file_put_contents($cached, $body);
        return json_decode($body, true) ?: [];
    }
}
