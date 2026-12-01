<?php

declare(strict_types=1);

namespace ComicReader;

/** Runs an external program without a shell, so file names never need quoting. */
final class Shell
{
    /**
     * @param list<string> $command program and arguments
     * @param array<string, string> $env extra environment variables
     * @return array{0: string, 1: string, 2: int} stdout, stderr, exit status
     */
    public static function run(array $command, array $env = []): array
    {
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env ? $env + getenv() : null);
        if ($proc === false) {
            throw new \RuntimeException("Cannot run {$command[0]}");
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [(string) $out, trim((string) $err), proc_close($proc)];
    }
}
