<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Contracts\Filesystem\Factory as Disks;
use Illuminate\Contracts\Filesystem\Filesystem;
use JsonException;
use Throwable;

/**
 * The deletion log as it lies outside the database (plan-WP-25 decision 13): one file an hour, numbered, never written over. The first line
 * says which one it is and until when it knows everything, the last one carries its hash, and each names the hash of the one before.
 * Ids, kinds, rules and times stand in it, nothing about a person.
 *
 * What it cannot see by itself is that the newest files are missing: whoever reads compares knowsUntil() with the time that counts.
 */
final readonly class OutsideLog
{
    /** What a long transaction wrote may be committed after the file of its hour; so each file looks back this far once more. */
    public const int LOOK_BACK_MINUTES = 60;

    private const string FOLDER = 'deletion-log';

    public function __construct(private Disks $disks) {}

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return string the hash of the file, which the next one names
     *
     * @throws OutsideLogBroken there is another file with this number, or the disk did not take it
     */
    public function write(int $number, CarbonImmutable $until, ?string $previous, array $lines): string
    {
        $body = self::json(['number' => $number, 'until' => $until->utc()->format('Y-m-d\TH:i:s.u\Z'), 'previous' => $previous, 'rows' => count($lines)])
            .implode('', array_map(self::json(...), $lines));
        $hash = hash('sha256', $body);
        $path = self::path($number);
        if ($this->has($number)) {
            throw OutsideLogBroken::because($number, 'there is a file with this number already');
        }
        $text = $body.self::json(['sha256' => $hash]);
        // Under another name first: the door reads every minute and must not find half a file.
        $half = "half/deletions-{$number}";
        if ($this->disk()->put($half, $text) !== true || $this->disk()->move($half, $path) !== true || $this->disk()->get($path) !== $text) {
            throw OutsideLogBroken::because($number, 'the disk did not take the file');
        }

        return $hash;
    }

    /** Until when the outside knows of every deletion; null when nothing lies there. */
    public function knowsUntil(): ?CarbonImmutable
    {
        $numbers = $this->numbers();

        return $numbers === [] ? null : $this->read(end($numbers))['until'];
    }

    public function has(int $number): bool
    {
        return $this->disk()->exists(self::path($number));
    }

    /**
     * Every line written since then, some of them twice. The whole chain is looked at, also what is older.
     *
     * @return Generator<int, array<string, mixed>>
     *
     * @throws OutsideLogBroken one is missing, half, or not the one that was written
     */
    public function since(CarbonImmutable $moment): Generator
    {
        $expected = null;
        $hash = null;
        foreach ($this->numbers() as $number) {
            if ($number !== ($expected ?? 1)) {
                throw OutsideLogBroken::because($expected ?? 1, 'the file is missing');
            }
            $file = $this->read($number);
            if ($file['previous'] !== $hash) {
                throw OutsideLogBroken::because($number, 'the file before it is not the one that was written');
            }
            if ($file['until']->greaterThan($moment)) {
                yield from $file['lines'];
            }
            [$expected, $hash] = [$number + 1, $file['sha256']];
        }
    }

    /**
     * @return array{number: int, until: CarbonImmutable, previous: string|null, sha256: string, lines: list<array<string, mixed>>}
     *
     * @throws OutsideLogBroken it is not as it was written
     * @throws OutsideLogAway
     */
    public function read(int $number): array
    {
        try {
            $text = $this->disk()->get(self::path($number)) ?? throw new OutsideLogAway;
        } catch (Throwable) {
            throw new OutsideLogAway;
        }
        $parts = explode("\n", $text);
        $last = $parts[count($parts) - 2] ?? '';
        $body = substr($text, 0, -strlen($last) - 1);
        try {
            /** @var array{sha256?: string} $foot */
            $foot = json_decode($last, true, flags: JSON_THROW_ON_ERROR);
            if (($foot['sha256'] ?? null) !== hash('sha256', $body)) {
                throw new JsonException('hash');
            }
            /** @var non-empty-list<array<string, mixed>> $lines */
            $lines = array_map(static fn (string $line): mixed => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", rtrim($body, "\n")));
        } catch (JsonException) {
            throw OutsideLogBroken::because($number, 'the file is not as it was written');
        }
        /** @var array{number: int, until: string, previous: string|null, rows: int} $head */
        $head = array_shift($lines);
        if ($head['number'] !== $number || $head['rows'] !== count($lines)) {
            throw OutsideLogBroken::because($number, 'the file is not as it was written');
        }

        return ['number' => $number, 'until' => CarbonImmutable::parse($head['until']), 'previous' => $head['previous'], 'sha256' => $foot['sha256'], 'lines' => $lines];
    }

    /**
     * @return list<int> every file that is there, by its number
     *
     * @throws OutsideLogAway
     */
    public function numbers(): array
    {
        $numbers = [];
        try {
            $paths = $this->disk()->files(self::FOLDER);
        } catch (Throwable) {
            throw new OutsideLogAway;
        }
        foreach ($paths as $path) {
            if (preg_match('/\A(\d{10})\.jsonl\z/', basename($path), $found) === 1) {
                $numbers[] = (int) $found[1];
            }
        }
        sort($numbers);

        return $numbers;
    }

    private static function path(int $number): string
    {
        return sprintf('%s/%010d.jsonl', self::FOLDER, $number);
    }

    /** @param  array<string, mixed>  $line */
    private static function json(array $line): string
    {
        return json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    }

    private function disk(): Filesystem
    {
        return $this->disks->disk((string) config('core.backup.outside_disk'));
    }
}
