<?php

declare(strict_types=1);

namespace ComicReader;

use ComicReader\Contents\Gcd;
use ComicReader\Contents\Source;

final readonly class Config
{
    /**
     * @param array<string, Imprint> $imprints keyed by imprint code
     * @param array{url: string, model: string, api_key?: string, fallback?: string|array{model: string, url?: string, api_key?: string}, timeout?: int, options?: array}|null $ollama null: no second pass
     * @param list<string> $trustedProxies addresses whose forwarding headers are believed
     */
    public function __construct(
        public string $data,
        public array $imprints,
        public int $pageCacheBytes = 5 * 1024 ** 3,
        public string $timezone = 'UTC',
        public string $bsdtar = 'bsdtar',
        public string $pdftoppm = 'pdftoppm',
        public string $tesseract = 'tesseract',
        public string $python = 'python3',
        public string $ocrLanguage = 'eng',
        public ?array $ollama = null,
        public string $prompt = '',
        public string $signIn = 'accounts',
        public string $userHeader = 'Remote-User',
        public array $trustedProxies = ['127.0.0.1', '::1'],
        public string $clientIpHeader = 'X-Forwarded-For',
    ) {}

    public static function load(string $path): self
    {
        if (!is_file($path)) {
            throw new \RuntimeException("Config file not found: $path (copy config.example.php)");
        }
        $c = require $path;
        $data = rtrim($c['data'], '/');
        $imprints = [];
        foreach ($c['imprints'] as $code => $i) {
            if (!preg_match('/^[a-z0-9_-]+$/', (string) $code)) {
                throw new \RuntimeException("Imprint code must be lowercase letters, digits, - or _: $code");
            }
            if (!in_array($i['stories'] ?? 'many', ['one', 'many'], true)) {
                throw new \RuntimeException("Imprint $code: 'stories' must be 'one' or 'many'");
            }
            if (isset($i['contents']) && !$i['contents'] instanceof Source) {
                throw new \RuntimeException("Imprint $code: 'contents' must be a ComicReader\\Contents\\Source");
            }
            if (isset($i['gcd_series']) && !isset($i['contents'])) {
                $i['contents'] = new Gcd((int) $i['gcd_series'], "$data/gcd", $c['gcd']['user'] ?? null, $c['gcd']['password'] ?? null);
            }
            $imprints[$code] = new Imprint(
                code: (string) $code,
                name: $i['name'],
                numberLabel: $i['number_label'] ?? 'Issue',
                library: rtrim($i['library'], '/'),
                index: rtrim($i['index'] ?? "$data/index/$code", '/'),
                numbering: $i['numbering'] ?? 'plain',
                stories: $i['stories'] ?? 'many',
                contents: $i['contents'] ?? null,
                scan: $i['scan'] ?? true,
                listHeadings: array_values(array_map('strval', (array) ($i['list_headings'] ?? []))),
                panelStories: array_values(array_map('strval', (array) ($i['panel_stories'] ?? []))),
                reprints: (bool) ($i['reprints'] ?? false),
            );
        }
        $signIn = $c['sign_in'] ?? 'accounts';
        if (!in_array($signIn, Auth::MODES, true)) {
            throw new \RuntimeException("sign_in must be one of: " . implode(', ', Auth::MODES));
        }
        return new self(
            data: $data,
            imprints: $imprints,
            pageCacheBytes: (int) ($c['page_cache_bytes'] ?? 5 * 1024 ** 3),
            timezone: $c['timezone'] ?? 'UTC',
            bsdtar: $c['bsdtar'] ?? 'bsdtar',
            pdftoppm: $c['pdftoppm'] ?? 'pdftoppm',
            tesseract: $c['tesseract'] ?? 'tesseract',
            python: $c['python'] ?? 'python3',
            ocrLanguage: $c['ocr_language'] ?? 'eng',
            ollama: $c['ollama'] ?? null,
            prompt: $c['prompt'] ?? dirname(__DIR__) . '/prompts/page.txt',
            signIn: $signIn,
            userHeader: $c['user_header'] ?? 'Remote-User',
            trustedProxies: $c['trusted_proxies'] ?? ['127.0.0.1', '::1'],
            clientIpHeader: $c['client_ip_header'] ?? 'X-Forwarded-For',
        );
    }

    public function imprint(string $code): ?Imprint
    {
        return $this->imprints[$code] ?? null;
    }
}
