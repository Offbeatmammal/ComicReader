<?php

declare(strict_types=1);

namespace ComicReader;

/**
 * Fixed-window counters in small files under {data}/limits, named by a hash so no username or address is kept as text.
 * Sign-in rules: every try counts against the address, 20 per 15 minutes; failures
 * count against the username from that address (5) and from anywhere (50). A stranger is held to 5 on someone's
 * username and 20 in all, so they cannot reach the 50 alone, and the owner is not locked out by them.
 * Fixed windows allow up to twice the limit across a boundary; use a sliding window if that ever matters.
 */
final readonly class RateLimit
{
    private const int WINDOW = 900;

    public function __construct(private string $dir) {}

    /** May this sign-in try go ahead? Counts the try against the address. */
    public function signinOpen(string $username, string $ip): bool
    {
        $u = mb_strtolower($username);
        return $this->hit("signin|ip|$ip", 20)
            && $this->hit("signin|user-ip|$u|$ip", 5, count: false)
            && $this->hit("signin|user|$u", 50, count: false);
    }

    public function signinFailed(string $username, string $ip): void
    {
        $u = mb_strtolower($username);
        $this->hit("signin|user-ip|$u|$ip", 5);
        $this->hit("signin|user|$u", 50);
    }

    /** Count one (unless $count is false) and say whether the bucket is still within $max this window. */
    public function hit(string $bucket, int $max, bool $count = true): bool
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return true; // cannot count (disk trouble): allow rather than lock everyone out
        }
        $fh = @fopen($this->dir . '/' . hash('sha256', "$bucket|" . self::WINDOW), 'c+');
        if ($fh === false) {
            return true;
        }
        flock($fh, LOCK_EX);
        $window = intdiv(time(), self::WINDOW);
        [$was, $n] = array_map('intval', explode(' ', trim((string) stream_get_contents($fh)) . ' 0 0'));
        $n = ($was === $window ? $n : 0) + ($count ? 1 : 0);
        if ($count) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, "$window $n");
        }
        flock($fh, LOCK_UN);
        fclose($fh);
        return $count ? $n <= $max : $n < $max;
    }
}
