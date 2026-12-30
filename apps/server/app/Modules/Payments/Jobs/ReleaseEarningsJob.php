<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Actions\Earnings\PlanReleases;
use App\Modules\Payments\Actions\Earnings\ReleaseEarning;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Once a day: shares get their day, and those whose day has come are ready to withdraw (plan-WP-13 decision 37). One notice a day per doctor. */
final class ReleaseEarningsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct()
    {
        // With the other long runs: the default queue hands a job out again after 90 seconds.
        $this->onQueue(QueueName::Reports->value);
    }

    public function handle(PlanReleases $plan, ReleaseEarning $release, MoneyNotices $notices, Clock $clock): void
    {
        $plan->handle();

        $now = $clock->now();
        $doctors = [];
        $last = null;
        do {
            // Behind the last one: a share that a complaint holds stays due for weeks.
            $due = DoctorEarning::query()->whereNull('released_at')->whereNull('ended_at')->where('release_at', '<=', $now)
                ->when($last !== null, static fn ($query) => $query->whereRaw('(release_at, id) > (?::timestamptz, ?::uuid)', [$last?->release_at?->format('Y-m-d H:i:s.uP'), $last?->id]))
                ->orderBy('release_at')->orderBy('id')->limit(PlanReleases::AT_ONCE)->get(['id', 'doctor_id', 'release_at']);
            foreach ($due as $earning) {
                try {
                    if ($release->handle($earning->id)) {
                        $doctors[$earning->doctor_id] = true;
                    }
                } catch (Throwable $e) {
                    // One share that fails does not keep the money of the others.
                    report($e);
                }
            }
            $last = $due->last();
        } while ($due->count() === PlanReleases::AT_ONCE);

        foreach (array_keys($doctors) as $doctorId) {
            $notices->doctor($doctorId, MoneyNotices::EARNINGS_READY, DhakaTime::date($now));
        }
    }
}
