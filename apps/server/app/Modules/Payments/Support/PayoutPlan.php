<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** On which days finance sends money to doctors, and what waits for it (plan-WP-24 decision 13). It only reminds: nothing is made or paid by it. */
final readonly class PayoutPlan
{
    /** Whoever may make a batch is reminded of it. */
    public const string RIGHT = 'payments.payout_runs.create';

    public function __construct(private SettingsService $settings, private Clock $clock) {}

    public function isToday(): bool
    {
        return $this->lastDay() === DhakaTime::date($this->clock->now());
    }

    /**
     * What was agreed to before the last day of the plan was over, and stands in no batch.
     *
     * @return Builder rows of withdrawal_requests with `due_at`, the end of that day
     */
    public function waiting(): Builder
    {
        $end = DhakaTime::dayEnd($this->lastDay());

        return DB::query()->fromSub(WithdrawalRequest::query()->where('status', 'approved')->where('decided_at', '<', $end)
            ->select(['id', 'decided_at'])->selectRaw('?::timestamptz AS due_at', [$end->subMinute()->format('Y-m-d H:i:s.uP')]), 'waiting');
    }

    /**
     * The last day of the plan that has come, today included.
     *
     * @param  string  $today  YYYY-MM-DD in Dhaka
     * @param  int  $weekday  1 = Monday, 7 = Sunday
     * @param  string|null  $firstBatch  every second week is counted from its week; without one every week is a week of the plan
     */
    public static function last(string $today, string $schedule, int $weekday, ?string $firstBatch): string
    {
        $on = static function (string $day) use ($weekday): CarbonImmutable {
            $day = CarbonImmutable::parse($day, 'UTC');

            return $day->subDays(($day->isoWeekday() - $weekday + 7) % 7);
        };
        $last = $on($today);
        if ($schedule === 'monthly') {
            return $last->subWeeks(intdiv($last->day - 1, 7))->toDateString();
        }
        $isBetween = $schedule === 'fortnightly' && $firstBatch !== null && intdiv((int) $on($firstBatch)->diffInDays($last), 7) % 2 !== 0;

        return ($isBetween ? $last->subWeek() : $last)->toDateString();
    }

    private function lastDay(): string
    {
        $schedule = $this->settings->enum('payouts.schedule');
        $first = $schedule === 'fortnightly' ? PayoutRun::query()->where('status', '<>', 'cancelled')->min('scheduled_for') : null;

        return self::last(DhakaTime::date($this->clock->now()), $schedule, $this->settings->int('payouts.run_weekday'), is_string($first) ? $first : null);
    }
}
