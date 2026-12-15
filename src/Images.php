<?php

declare(strict_types=1);

namespace ComicReader;

/**
 * Page images: extracts one entry from the archive, resizes with GD only when asked for a smaller width,
 * and caches the result under {data}/cache. The library is never written to.
 */
final readonly class Images
{
    private const int THUMB_WIDTH = 240;
    /** Resolution PDF pages are rendered at, here and by the scanner (Scan\Archive). */
    public const int PDF_DPI = 150;
    /** The widths reader.js asks for (its BUCKETS); any other width is rounded up to one of these. */
    public const array WIDTHS = [800, 1200, 1600, 2000, 2800, 4000];

    public static function bucket(int $width): int
    {
        foreach (self::WIDTHS as $w) {
            if ($w >= $width) {
                return $w;
            }
        }
        return self::WIDTHS[array_key_last(self::WIDTHS)];
    }

    public function __construct(private Config $config) {}

    /** Scale to a width, keeping the shape. Some GD builds (macOS) have no bicubic filter: bilinear then. */
    public static function scale(\GdImage $image, int $width): \GdImage|false
    {
        return imagescale($image, $width, -1, IMG_BICUBIC) ?: imagescale($image, $width, -1, IMG_BILINEAR_FIXED);
    }

    /** Serve the scanner's thumbnail, or build and cache one when it is missing. */
    public function serveThumb(array $page): void
    {
        $path = $this->thumbFile($page);
        $this->send($path, self::typeOf($path), 't' . $page['id'] . '-' . filemtime($path));
    }

    /** The page's thumbnail file: the scanner's, or one built and cached here. */
    public function thumbFile(array $page): string
    {
        $scannerThumb = $page['thumb'] ? $this->imprintOf($page)->thumbPath((int) $page['number'], $page['thumb']) : null;
        return $scannerThumb !== null && is_file($scannerThumb) ? $scannerThumb : $this->cached($page, self::THUMB_WIDTH, 'thumbs');
    }

    public function servePage(array $page, ?int $width, string $bucket = 'pages'): void
    {
        $path = $this->cached($page, $width, $bucket);
        $this->send($path, self::typeOf($path), basename($path, '.' . pathinfo($path, PATHINFO_EXTENSION)));
    }

    /** The page at a width, from {data}/cache, extracted and stored there first if missing. */
    private function cached(array $page, ?int $width, string $bucket): string
    {
        $tag = sprintf('%d-%s-%s-%s', $page['id'], $width ?? 'o', $page['issue_size'], $page['issue_mtime'])
            . (isset($page['pair_entry']) ? '-j' . $page['pair_with'] : '');
        $dir = "{$this->config->data}/cache/$bucket";
        $cached = array_find(array_map(fn(string $e) => "$dir/$tag.$e", ['jpg', 'png', 'webp', 'gif']), fn(string $f) => is_file($f));
        if ($cached === null) {
            [$bytes, $type] = $this->render(isset($page['pair_entry']) ? $this->joined($page) : $this->extract($page), $width);
            $cached = "$dir/$tag." . self::extension($type);
            self::writeAtomic($cached, $bytes);
        } else {
            touch($cached); // LRU: bin/vacuum.php deletes the least recently used files first
        }
        return $cached;
    }

    /** Raw bytes of one archive entry. Archive type is detected from its magic bytes, not the extension. */
    public function extract(array $page): string
    {
        $imprint = $this->imprintOf($page);
        $archive = $imprint->library . '/' . $page['file'];
        if (str_contains($page['file'], '..') || !is_file($archive)) {
            throw new NotFound('Archive not found: ' . $page['file']);
        }
        $magic = file_get_contents($archive, length: 4);
        if ($magic === '%PDF') {
            // PDF issues: the scanner named page N "page-N.jpg" (pdftoppm); render that page the same way.
            if (!preg_match('/^page-(\d+)\.jpg$/', $page['entry'], $m)) {
                throw new NotFound("Entry not found: {$page['entry']}");
            }
            [$bytes, $err, $status] = Shell::run([$this->config->pdftoppm, '-f', $m[1], '-l', $m[1], '-r', (string) self::PDF_DPI,
                '-jpeg', '-singlefile', $archive]);
            if ($status !== 0) {
                throw new \RuntimeException("pdftoppm failed on $archive: $err");
            }
        } elseif ($magic === "PK\x03\x04") {
            $zip = new \ZipArchive();
            if ($zip->open($archive, \ZipArchive::RDONLY) !== true) {
                throw new \RuntimeException("Cannot open zip: $archive");
            }
            $bytes = $zip->getFromName($page['entry']);
            $zip->close();
        } else {
            // bsdtar matches entry names as patterns, so escape the pattern characters.
            $pattern = addcslashes($page['entry'], '\\*?[');
            [$bytes, $err, $status] = Shell::run([$this->config->bsdtar, '-xOf', $archive, $pattern]);
            if ($status !== 0) {
                throw new \RuntimeException("bsdtar failed on $archive: $err");
            }
        }
        if ($bytes === false || $bytes === '') {
            throw new NotFound("Entry not found: {$page['entry']}");
        }
        return $bytes;
    }

    /** A spread scanned as two halves (Editor::pair): both side by side, the right one scaled to the left's height. */
    private function joined(array $page): string
    {
        $left = $this->extract($page);
        $l = @imagecreatefromstring($left);
        $r = @imagecreatefromstring($this->extract(['entry' => $page['pair_entry']] + $page));
        if ($l === false || $r === false) {
            return $left; // a half GD can't read: the left half alone beats no page
        }
        [$lw, $lh] = [imagesx($l), imagesy($l)];
        $r = imagescale($r, max(1, (int) round(imagesx($r) * $lh / imagesy($r))), $lh) ?: $r;
        $out = imagecreatetruecolor($lw + imagesx($r), $lh);
        imagecopy($out, $l, 0, 0, 0, 0, $lw, $lh);
        imagecopy($out, $r, $lw, 0, 0, 0, imagesx($r), $lh);
        ob_start();
        imagejpeg($out, null, 90);
        return (string) ob_get_clean();
    }

    /** @return array{0: string, 1: string} bytes and MIME type; original bytes unless a smaller width is asked for */
    private function render(string $bytes, ?int $width): array
    {
        $info = getimagesizefromstring($bytes);
        $type = $info['mime'] ?? 'application/octet-stream';
        if ($width === null || $info === false || $width >= $info[0]) {
            return [$bytes, $type];
        }
        $src = @imagecreatefromstring($bytes); // corrupt scans: GD warns and may fail
        $dst = $src === false ? false : self::scale($src, $width);
        if ($dst === false) {
            return [$bytes, $type]; // let the browser show whatever part of the image it can decode
        }
        ob_start();
        imagejpeg($dst, null, 85);
        return [(string) ob_get_clean(), 'image/jpeg'];
    }

    private function send(string $path, string $type, string $etag): void
    {
        $etag = '"' . $etag . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: private, max-age=604800');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return;
        }
        header('Content-Type: ' . $type);
        header('Content-Length: ' . filesize($path));
        readfile($path);
    }

    /** Write through a uniquely named temporary file, so readers and other writers never see half a file. */
    public static function writeAtomic(string $path, string $bytes): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $bytes);
        rename($tmp, $path);
    }

    private function imprintOf(array $page): Imprint
    {
        return $this->config->imprint($page['imprint_code'])
            ?? throw new NotFound("Imprint not configured: {$page['imprint_code']}");
    }

    private static function extension(string $type): string
    {
        return match ($type) {
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    private static function typeOf(string $path): string
    {
        return match (pathinfo($path, PATHINFO_EXTENSION)) {
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }
}
