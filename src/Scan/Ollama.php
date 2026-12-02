<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Images;

/**
 * Asks a vision model served by Ollama (https://ollama.com) about a page. Any model that accepts images works;
 * set it in config.php ('ollama' => ['model' => ...]). Pages are sent at 1024 pixels wide, enough to read titles.
 */
final readonly class Ollama implements PageJudge
{
    private const int WIDTH = 1024;

    public function __construct(
        private string $url,
        private string $name,
        private int $timeout = 300,
        private array $options = ['temperature' => 0],
        private ?string $apiKey = null, // for Ollama's cloud API (https://ollama.com), which needs no Ollama installed
    ) {}

    public function model(): string
    {
        return $this->name;
    }

    public function look(string $imagePath, string $prompt): Answer
    {
        // the cloud API names a model without the "-cloud" / ":cloud" tag a local Ollama uses to relay it
        $model = str_contains($this->url, 'ollama.com') ? (string) preg_replace('/[-:]cloud$/', '', $this->name) : $this->name;
        $body = json_encode(['model' => $model, 'prompt' => $prompt, 'images' => [self::encode($imagePath)],
            'format' => 'json', 'stream' => false, 'options' => $this->options], JSON_THROW_ON_ERROR);
        $reply = @file_get_contents(rtrim($this->url, '/') . '/api/generate', false, stream_context_create(['http' => [
            'method' => 'POST', 'content' => $body,
            'header' => "Content-Type: application/json\r\n" . ($this->apiKey ? "Authorization: Bearer {$this->apiKey}\r\n" : ''),
            'timeout' => $this->timeout, 'ignore_errors' => true,
        ]]));
        $status = (int) (preg_match('#^HTTP/\S+ (\d+)#', http_get_last_response_headers()[0] ?? '', $m) ? $m[1] : 0);
        if ($reply === false || $status !== 200) {
            throw new \RuntimeException("Ollama at {$this->url} answered " . ($status ?: 'nothing') . ': ' . substr((string) $reply, 0, 200));
        }
        $text = (string) (json_decode($reply, true)['response'] ?? '');
        $answer = json_decode($text, true);
        if (!is_array($answer) && preg_match('/\{.*\}/s', $text, $m)) { // a model that wrapped its JSON in words
            $answer = json_decode($m[0], true);
        }
        return Answer::fromArray(is_array($answer) ? $answer : []);
    }

    private static function encode(string $path): string
    {
        $bytes = (string) file_get_contents($path);
        $image = @imagecreatefromstring($bytes);
        if ($image !== false && imagesx($image) > self::WIDTH) {
            ob_start();
            imagejpeg(Images::scale($image, self::WIDTH), null, 85);
            $bytes = (string) ob_get_clean();
        }
        return base64_encode($bytes);
    }
}
