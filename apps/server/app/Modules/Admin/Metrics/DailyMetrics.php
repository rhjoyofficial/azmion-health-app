<?php

declare(strict_types=1);

namespace App\Modules\Admin\Metrics;

use App\Core\Reports\Number;
use App\Core\Reports\Numbers;
use App\Core\Reports\Span;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Writes the numbers of a day into `daily_metrics`, one line for each (plan-WP-24 decision 4). A 0 is written too: a day without a line was
 * not counted, and no page takes that for a 0. Reports never read these lines, they ask the tables the numbers come from.
 */
final readonly class DailyMetrics
{
    public function __construct(private Numbers $numbers) {}

    /** @throws RuntimeException after all the others are written: which numbers could not be read */
    public function store(string $day): void
    {
        $span = Span::day($day);
        $unread = [];
        $why = null;
        foreach (array_filter($this->numbers->all(), static fn (Number $number): bool => $number->isKept()) as $key => $number) {
            try {
                DB::transaction(static function () use ($key, $number, $span, $day): void {
                    // The night and "count again" for the same day come one after the other: the later one has read the later rows.
                    DB::statement("SELECT pg_advisory_xact_lock(hashtextextended('daily_metrics:' || ?, 0))", [$day]);
                    DB::statement(<<<'SQL'
                        INSERT INTO daily_metrics (day, metric, dimension, value) VALUES (?, ?, '', ?)
                        ON CONFLICT (day, metric, dimension) DO UPDATE SET value = excluded.value, updated_at = now() WHERE daily_metrics.value <> excluded.value
                        SQL, [$day, $key, $number->of($span)[0]->value]);
                });
            } catch (Throwable $e) {
                $unread[] = $key;
                $why ??= $e;
            }
        }
        if ($unread !== []) {
            throw new RuntimeException("the numbers of {$day} are not complete: ".implode(', ', $unread), previous: $why);
        }
    }

    /** @return array<string, int> number => value of a day that the night has counted */
    public function of(string $day): array
    {
        return DB::table('daily_metrics')->where('day', $day)->where('dimension', '')->pluck('value', 'metric')->map(static fn (mixed $value): int => (int) $value)->all();
    }
}
