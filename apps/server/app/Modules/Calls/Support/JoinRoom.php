<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Time\Clock;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * The folder PHP and the film joiner share (plan-WP-16 decision 32), and the only code that touches it. It lies in memory: the pieces of
 * one person of one call stand in it in clear while they are put together, never more. The other side is infra/local/film-joiner/join.py.
 *
 *   in      `v1`, `a1`, ... the pieces, `order`, and at last the empty file `go`. The joiner can only read here.
 *   out     film.mp4. A program that may have been taken over writes here; it is dead before the sign comes.
 *   signs   what the script says, each time with the mark of the order.
 *
 * Whoever changes something in it holds alone().
 */
final class JoinRoom
{
    private const string LOCK = 'calls.film_joiner';

    /** The joiner writes `idle` anew twice a second. */
    private const int IDLE_IS_FRESH_SECONDS = 15;

    /** So often it is asked, four times a second, before it counts as away. */
    private const int LOOKS = 20;

    public function __construct(private readonly Clock $clock) {}

    /**
     * One worker at a time. The lock ends with the connection, so a killed worker leaves none behind.
     *
     * @param  Closure(): void  $work
     * @return bool false: another worker is there, nothing was done
     */
    public function alone(Closure $work): bool
    {
        if (! DB::scalar('SELECT pg_try_advisory_lock(hashtext(?))', [self::LOCK])) {
            return false;
        }
        try {
            $work();

            return true;
        } finally {
            $this->clear();
            DB::select('SELECT pg_advisory_unlock(hashtext(?))', [self::LOCK]);
        }
    }

    /** Can it take a film now? After each one its sign is gone until it looks again, so the next film comes a moment too early. */
    public function isReady(): bool
    {
        for ($look = 0; $look < self::LOOKS; $look++) {
            if ($this->isIdle()) {
                return true;
            }
            Sleep::for(250)->milliseconds();
        }

        return false;
    }

    /** Asked once and at once: for the health page, which may not wait. */
    public function isIdle(): bool
    {
        $sign = $this->path('signs/idle');
        clearstatcache(true, $sign);

        return is_file($sign) && $this->clock->now()->getTimestamp() - (int) filemtime($sign) <= self::IDLE_IS_FRESH_SECONDS;
    }

    /** @param  iterable<string>  $bytes */
    public function lay(string $name, iterable $bytes): void
    {
        $file = fopen($this->path("in/{$name}"), 'wb') ?: throw new RuntimeException('The folder of the film joiner cannot be written.');
        try {
            foreach ($bytes as $part) {
                if (fwrite($file, $part) !== strlen($part)) {
                    throw new RuntimeException('The folder of the film joiner is full.');
                }
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * @param  list<int>  $pictures  where each piece begins on the clock of the recording, in ms
     * @param  list<int>  $sounds
     */
    public function start(string $mark, array $pictures, array $sounds, int $seconds): void
    {
        $this->lay('order', [json_encode(['mark' => $mark, 'v' => $pictures, 'a' => $sounds, 'seconds' => $seconds], JSON_THROW_ON_ERROR)]);
        $this->lay('go', ['']);
    }

    /** What stands behind this mark: the words after it, or null when there is no such sign. */
    public function sign(string $name, string $mark): ?string
    {
        $path = $this->path("signs/{$name}");
        clearstatcache(true, $path);
        $text = is_file($path) ? rtrim((string) @file_get_contents($path, length: 200), "\n") : '';

        return str_starts_with($text, "{$mark} ") ? substr($text, strlen($mark) + 1) : null;
    }

    /**
     * The film, only after the sign `done`: then nothing runs any more that could exchange it. A link or a pipe is none.
     *
     * @return resource
     */
    public function film()
    {
        $path = $this->path('out/film.mp4');
        clearstatcache(true, $path);
        $isFile = file_exists($path) && filetype($path) === 'file';

        return ($isFile ? fopen($path, 'rb') : false) ?: throw new RuntimeException('The film joiner left no film.');
    }

    /** Takes everything away but `idle`; `go` first, so the joiner stops. It follows no link. */
    public function clear(): void
    {
        $names = [$this->path('in/go')];
        foreach (['in', 'out'] as $folder) {
            foreach (is_dir($this->path($folder)) ? scandir($this->path($folder)) ?: [] : [] as $name) {
                if (! in_array($name, ['.', '..', 'go'], true)) {
                    $names[] = $this->path("{$folder}/{$name}");
                }
            }
        }
        // Array and no shell; whole paths, so no name can be read as an option.
        foreach (array_chunk($names, 500) as $some) {
            Process::timeout(60)->run(['rm', '-rf', '--one-file-system', '--', ...$some])->throw();
        }
    }

    private function path(string $name): string
    {
        return config()->string('core.recordings.folder')."/{$name}";
    }
}
