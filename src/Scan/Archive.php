<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Images;
use ComicReader\Shell;

/**
 * Unpacks one issue (CBZ, CBR, CB7 or PDF) into a folder. The site later reads single pages straight from the
 * archive (Images::extract()), so page names here must be the archive's own entry names, and PDF pages must be
 * rendered the same way as there.
 */
final readonly class Archive
{
    public const array EXTENSIONS = ['cbz', 'zip', 'cbr', 'rar', 'cb7', '7z', 'pdf'];
    private const array IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    public function __construct(private string $bsdtar = 'bsdtar', private string $pdftoppm = 'pdftoppm') {}

    /** @return list<string> page names in reading order */
    public function unpack(string $file, string $dir): array
    {
        $magic = (string) file_get_contents($file, length: 4);
        if ($magic === '%PDF') {
            $this->check(Shell::run([$this->pdftoppm, '-r', (string) Images::PDF_DPI, '-jpeg', $file, "$dir/page"]), 'pdftoppm');
        } elseif ($magic === "PK\x03\x04") {
            $zip = new \ZipArchive();
            if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
                throw new \RuntimeException('cannot open zip');
            }
            $zip->extractTo($dir);
            $zip->close();
        } else {
            $this->check(Shell::run([$this->bsdtar, '-xf', $file, '-C', $dir]), 'bsdtar');
        }
        $pages = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $f) {
            $name = substr($f->getPathname(), strlen($dir) + 1);
            if (in_array(strtolower($f->getExtension()), self::IMAGES, true)
                && !str_starts_with($f->getFilename(), '.') && !str_contains(strtolower($name), '__macosx')) {
                $pages[] = $name;
            }
        }
        usort($pages, strnatcasecmp(...));
        return $pages;
    }

    /** @param array{0: string, 1: string, 2: int} $result */
    private function check(array $result, string $tool): void
    {
        if ($result[2] !== 0) {
            throw new \RuntimeException("$tool failed: {$result[1]}");
        }
    }
}
