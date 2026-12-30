<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Earnings\PayShift;
use App\Modules\Payments\Contracts\DutyHours;
use App\Modules\Payments\Models\DoctorEarning;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The hours of a duty shift become money (plan-WP-13 decision 51): right after the shift was closed, for that one, and once a night for every shift
 * of the last weeks, for what a dead worker left. Twice does no harm: a doctor has one row per shift.
 */
final class PayShiftJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    /** How far back the nightly run looks. */
    private const int DAYS = 60;

    public int $timeout = 300;

    /** @param string|null $shiftId null: every closed shift of the last weeks */
    public function __construct(public readonly ?string $shiftId = null)
    {
        // With the other long runs: the default queue hands a job out again after 90 seconds.
        $this->onQueue(QueueName::Reports->value);
    }

    public function handle(PayShift $pay, DutyHours $hours, Clock $clock): void
    {
        if ($this->shiftId !== null) {
            $pay->handle($this->shiftId);

            return;
        }
        // The very first run takes every shift there ever was.
        $since = DoctorEarning::query()->where('kind', 'shift')->exists() ? $clock->now()->subDays(self::DAYS) : CarbonImmutable::createFromTimestampUTC(0);
        $after = null;
        do {
            $shifts = $hours->closedSince($since, self::AT_ONCE, $after);
            foreach ($shifts as $shiftId) {
                try {
                    $pay->handle($shiftId);
                } catch (Throwable $e) {
                    // One shift that fails does not keep the pay of the others.
                    report($e);
                }
                $after = $shiftId;
            }
        } while (count($shifts) === self::AT_ONCE);
    }
}
