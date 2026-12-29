<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Factory as Disks;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Throwable;

/**
 * The lists of what was signed, outside the database (plan-WP-17 decision 23): one line for each version with its key and both hashes. A list is
 * written once and never touched again; its name says when. The disks do not throw, they answer false, so every answer is looked at.
 */
final readonly class SealLists
{
    private const string FOLDER = 'rx-seals';

    private const string TIME = 'Y-m-d-His';

    public function __construct(private Disks $disks, private Clock $clock) {}

    /**
     * The names, the oldest first, with the time each one was written at.
     *
     * @return array<string, CarbonImmutable|null> null: this is no name of ours
     */
    public function names(): array
    {
        $names = [];
        foreach ($this->disk()->files(self::FOLDER) as $path) {
            $names[$path] = preg_match('/\A(\d{4}-\d{2}-\d{2}-\d{6})-[a-z0-9]{8}\.txt\z/', basename($path), $time) === 1
                ? CarbonImmutable::createFromFormat(self::TIME, $time[1], 'UTC') : null;
        }
        ksort($names);

        return $names;
    }

    /** @return array<string, string>|null id of the version => key and hashes; null when the list is not whole */
    public function read(string $path): ?array
    {
        $text = $this->disk()->get($path);
        if ($text === null || ! str_ends_with($text, "\n")) {
            return null;
        }
        $lines = [];
        foreach (explode("\n", rtrim($text, "\n")) as $line) {
            if (preg_match('/\A([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}) (\S+ [0-9a-f]{64} [0-9a-f]{64})\z/', $line, $part) !== 1) {
                return null;
            }
            $lines[$part[1]] = $part[2];
        }

        return $lines;
    }

    /**
     * Writes a new list and reads it back: only then it is there.
     *
     * @param  array<string, string>  $lines  id of the version => key and hashes
     */
    public function write(array $lines): bool
    {
        $text = implode('', array_map(static fn (string $id, string $line): string => "{$id} {$line}\n", array_keys($lines), $lines));
        $path = self::FOLDER.'/'.$this->clock->now()->utc()->format(self::TIME).'-'.strtolower(Str::random(8)).'.txt';
        try {
            return $this->disk()->put($path, $text) === true && $this->disk()->get($path) === $text;
        } catch (Throwable) {
            return false;
        }
    }

    private function disk(): Filesystem
    {
        return $this->disks->disk((string) config('core.rx_seal.list_disk'));
    }
}
