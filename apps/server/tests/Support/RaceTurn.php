<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Turn order for a race between two forked children (WP-09 step 7: gate-wave10 lost the order once). The child that
 * goes first signals as soon as its write is done inside its still-open transaction, so its locks are held from then
 * on; the other child waits for that signal before it starts. A fixed head start (usleep 150 ms) is not enough on a
 * loaded machine: the first child could reach its locks after the second one.
 */
final class RaceTurn
{
    public static function path(): string
    {
        return sys_get_temp_dir().'/dorodi-race-turn-'.bin2hex(random_bytes(8));
    }

    public static function signal(string $path): void
    {
        if (file_put_contents($path, 'held') === false) {
            throw new RuntimeException("RaceTurn: cannot write {$path}");
        }
    }

    public static function await(string $path, int $timeoutMs = 10_000): void
    {
        $deadline = hrtime(true) + $timeoutMs * 1_000_000;
        clearstatcache(true, $path);
        while (! is_file($path)) {
            if (hrtime(true) > $deadline) {
                throw new RuntimeException("RaceTurn: no signal at {$path} after {$timeoutMs} ms");
            }
            usleep(2_000);
            clearstatcache(true, $path);
        }
    }

    public static function cleanUp(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
