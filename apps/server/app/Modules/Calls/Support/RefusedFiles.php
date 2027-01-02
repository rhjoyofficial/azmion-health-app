<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Files\Intake;
use Carbon\CarbonImmutable;

/**
 * Which clear files of a piece were refused, how often and since when (plan-WP-16 decision 27). A refusal belongs to the file: name, time
 * of writing and size. A new file, also one under an old name, begins at zero.
 */
final class RefusedFiles
{
    /** A clear file is refused so often, and since so long, before it may go. */
    private const int TIMES = 2;

    private const int HOURS = 24;

    public function __construct(private readonly Intake $intake) {}

    /**
     * What the piece says after one more round in which every file was refused.
     *
     * @param  array<string, array{written: int, size: int, times: int, from: string}>  $before
     * @param  array<string, CarbonImmutable>  $refused  name => when it was written
     * @return array<string, array{written: int, size: int, times: int, from: string}>
     */
    public function after(array $before, array $refused, CarbonImmutable $now): array
    {
        $all = [];
        foreach ($refused as $key => $writtenAt) {
            $size = $this->intake->size($key);
            $old = self::isSame($before[$key] ?? null, $writtenAt, $size) ? $before[$key] : null;
            $all[$key] = ['written' => $writtenAt->getTimestamp(), 'size' => $size, 'times' => ($old['times'] ?? 0) + 1, 'from' => $old['from'] ?? $now->toIso8601String()];
        }

        return $all;
    }

    /**
     * Was this very file refused often and long enough?
     *
     * @param  array<string, array{written: int, size: int, times: int, from: string}>  $refused
     */
    public function isRefused(array $refused, string $key, CarbonImmutable $writtenAt, CarbonImmutable $now): bool
    {
        $one = $refused[$key] ?? null;

        return $one !== null && $one['times'] >= self::TIMES && CarbonImmutable::parse($one['from'])->lessThanOrEqualTo($now->subHours(self::HOURS))
            && self::isSame($one, $writtenAt, $this->intake->size($key));
    }

    /** @param  array{written: int, size: int, times: int, from: string}|null  $one */
    private static function isSame(?array $one, CarbonImmutable $writtenAt, int $size): bool
    {
        return $one !== null && $one['written'] === $writtenAt->getTimestamp() && $one['size'] === $size;
    }
}
