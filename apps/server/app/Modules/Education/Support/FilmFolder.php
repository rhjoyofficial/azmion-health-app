<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Time\Clock;
use App\Modules\Education\Models\HealthVideoRun;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * The folder PHP and the film cutter share (plan-WP-23 decisions 6 and 7), and the only code that touches it. There is never more
 * than one film in it. The other side is infra/local/film-cutter/cut.sh.
 *
 *   in      `film`, `order`, and at last the empty file `go`. The cutter can only read here.
 *   out     the results. A program that may have been taken over writes here: nothing in it is believed or followed.
 *   signs   what the script of the cutter says, each time with the number of the run and the try. PHP takes no other sign.
 *
 * Whoever changes something in it holds alone().
 */
final class FilmFolder
{
    public const array RESULTS = ['standard' => 'standard.mp4', 'low_data' => 'low.mp4', 'cover' => 'cover.jpg'];

    private const array SIGNS = ['started', 'length', 'done', 'failed', 'lost'];

    /** The cutter writes `idle` anew every few seconds. */
    private const int IDLE_IS_FRESH_SECONDS = 60;

    private const string LOCK = 'education.film_folder';

    public function __construct(private readonly Clock $clock) {}

    /**
     * One worker at a time. There is one worker for this queue, but during a release an old one may still work while the new one
     * begins. The lock ends with the connection, so a killed worker leaves none behind.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T|null null also when another worker is there: then nothing is done, the next minute looks again
     */
    public function alone(Closure $work): mixed
    {
        if (! DB::scalar('SELECT pg_try_advisory_lock(hashtext(?))', [self::LOCK])) {
            return null;
        }
        try {
            return $work();
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtext(?))', [self::LOCK]);
        }
    }

    /** "Nothing to do": the cutter lives, has no film and all its helpers have ended. */
    public function isIdle(): bool
    {
        $sign = $this->path('signs/idle');
        clearstatcache(true, $sign);

        return is_file($sign) && $this->clock->now()->getTimestamp() - (int) filemtime($sign) <= self::IDLE_IS_FRESH_SECONDS;
    }

    public function isStarted(): bool
    {
        clearstatcache(true, $this->path('in/go'));

        return file_exists($this->path('in/go'));
    }

    /**
     * Lays the film down and gives back what arrived.
     *
     * @param  iterable<string>  $chunks
     * @return array{bytes: int, sha256: string}
     */
    public function layFilm(iterable $chunks): array
    {
        $film = fopen($this->path('in/film'), 'wb') ?: throw new RuntimeException('The folder of the films cannot be written.');
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            foreach ($chunks as $chunk) {
                if (fwrite($film, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('The folder of the films is full.');
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
            }
        } finally {
            fclose($film);
        }

        return ['bytes' => $bytes, 'sha256' => hash_final($hash)];
    }

    /** @return resource the film as it was laid down */
    public function film()
    {
        return fopen($this->path('in/film'), 'rb') ?: throw new RuntimeException('The film is not in the folder.');
    }

    /** The cutter reads the order only when `go` stands there. */
    public function layOrder(FilmOrder $order): void
    {
        self::write($this->path('in/order'), $order->text());
    }

    public function start(): void
    {
        self::write($this->path('in/go'), '');
    }

    public function order(): ?FilmOrder
    {
        $path = $this->path('in/order');
        clearstatcache(true, $path);

        return is_file($path) ? FilmOrder::parse((string) file_get_contents($path)) : null;
    }

    /** What stands behind the number of this run and try: a word, the seconds, or nothing (''). Null: no such sign for them. */
    public function sign(string $name, HealthVideoRun $run): ?string
    {
        $path = $this->path("signs/{$name}");
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return null;
        }
        [$number, $try, $word] = explode(' ', rtrim((string) file_get_contents($path, length: 200), "\n"), 3) + ['', '', ''];

        return "{$number} {$try}" === FilmOrder::mark($run) ? $word : null;
    }

    /**
     * Takes one result into a private folder, once: only a plain file, without following a link and without waiting for a pipe, at
     * most one byte more than allowed. PHP's own fopen() can do neither of the two. What is checked and stored is this copy.
     *
     * @param  key-of<self::RESULTS>  $result
     * @param  string  $private  a folder of this worker
     * @return string|null the copy; null when there is no such file or it is too large
     */
    public function take(string $result, int $maxBytes, string $private): ?string
    {
        $from = $this->path('out/'.self::RESULTS[$result]);
        clearstatcache(true, $from);
        if (! file_exists($from) || filetype($from) !== 'file') {
            return null;
        }
        $to = "{$private}/{$result}";

        return $this->copy($from, $to, $maxBytes) ? $to : null;
    }

    /** False also for an empty file: that is what a pipe without a writer gives. */
    public function copy(string $from, string $to, int $maxBytes): bool
    {
        $taken = Process::timeout(300)->run(['dd', "if={$from}", "of={$to}", 'bs=1M', 'count='.($maxBytes + 1), 'iflag=nofollow,nonblock,fullblock,count_bytes', 'status=none']);
        clearstatcache(true, $to);

        return $taken->successful() && is_file($to) && filesize($to) > 0 && filesize($to) <= $maxBytes;
    }

    /**
     * Takes everything away but `idle`; `go` first, so the cutter stops. It can be done again at any time. It follows no link. When the
     * cutter left more names than any film makes, nothing is touched and the health page is red (FilmCutterCheck).
     *
     * @return bool whether the folder is empty now
     */
    public function clear(): bool
    {
        $names = [];
        $out = opendir($this->path('out')) ?: throw new RuntimeException('The folder of the films cannot be read.');
        while (($name = readdir($out)) !== false) {
            if ($name !== '.' && $name !== '..') {
                $names[] = $this->path("out/{$name}");
            }
            if (count($names) > FilmCutterCheck::MAX_NAMES) {
                closedir($out);

                return false;
            }
        }
        closedir($out);

        $in = array_map(fn (string $name): string => $this->path("in/{$name}"), ['go', 'go.new', 'order', 'order.new', 'film']);
        $signs = array_map(fn (string $name): string => $this->path("signs/{$name}"), self::SIGNS);

        // Array and no shell; whole paths, so no name can be read as an option.
        return Process::timeout(300)->run(['rm', '-rf', '--one-file-system', '--', ...$in, ...$names, ...$signs])->successful();
    }

    /** An empty folder that only this worker sees; what a killed worker left in it goes first. Only inside alone(). */
    public function makePrivate(): string
    {
        $this->removePrivate();
        if (! mkdir($this->private(), 0700)) {
            throw new RuntimeException('No private folder for the results.');
        }

        return $this->private();
    }

    public function removePrivate(): void
    {
        File::deleteDirectory($this->private());
    }

    /** Named after the folder of the films: tests run beside each other, each with a folder of its own. */
    private function private(): string
    {
        return sys_get_temp_dir().'/film-results-'.substr(hash('sha256', $this->path('')), 0, 12);
    }

    private function path(string $name): string
    {
        return config()->string('core.films.folder')."/{$name}";
    }

    /** Whole or not at all. */
    private static function write(string $path, string $text): void
    {
        if (file_put_contents("{$path}.new", $text) !== strlen($text) || ! rename("{$path}.new", $path)) {
            throw new RuntimeException('The folder of the films cannot be written.');
        }
    }
}
