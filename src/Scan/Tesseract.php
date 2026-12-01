<?php

declare(strict_types=1);

namespace ComicReader\Scan;

use ComicReader\Shell;

/**
 * OCR with the tesseract command. Pages are scaled down and made grey first: full-size scans are slower to read and
 * no more accurate. Page segmentation mode 11 ("sparse text") suits speech balloons scattered over a page.
 */
final readonly class Tesseract implements TextReader
{
    private const int MIN_CONFIDENCE = 30;

    public function __construct(private string $command = 'tesseract', private string $language = 'eng') {}

    public function read(string $imagePath, bool $spread): array
    {
        $image = @imagecreatefromstring((string) file_get_contents($imagePath));
        if ($image === false) {
            throw new \RuntimeException('not an image GD can read');
        }
        $width = $spread ? 2400 : 1400;
        if (imagesx($image) > $width) {
            $image = imagescale($image, $width, -1, IMG_BILINEAR_FIXED);
        }
        imagefilter($image, IMG_FILTER_GRAYSCALE);
        [$w, $h] = [imagesx($image), imagesy($image)];
        $tmp = tempnam(sys_get_temp_dir(), 'cr-ocr') . '.png';
        try {
            imagepng($image, $tmp, 1);
            [$tsv, $err, $status] = Shell::run([$this->command, $tmp, '-', '-l', $this->language, '--psm', '11', 'tsv'],
                ['OMP_THREAD_LIMIT' => '1']);
        } finally {
            @unlink($tmp);
        }
        if ($status !== 0) {
            throw new \RuntimeException("tesseract failed: $err");
        }
        $words = [];
        foreach (array_slice(explode("\n", $tsv), 1) as $line) {
            $c = explode("\t", $line);
            if (count($c) < 12 || trim($c[11]) === '' || (float) $c[10] < self::MIN_CONFIDENCE) {
                continue;
            }
            $words[] = new Word(trim($c[11]), round((int) $c[7] / $h, 3), round((int) $c[6] / $w, 3), (int) $c[10]);
        }
        return $words;
    }
}
