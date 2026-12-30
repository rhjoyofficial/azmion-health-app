<?php

declare(strict_types=1);

namespace App\Modules\Support\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Support\Models\Review;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * On the first of the month: the public number of each doctor (plan-WP-15 decision 38), and the only writer of `doctor_ratings`. A number
 * moves only when `reviews.group_size` reviews or more have come or gone since the last time, else a doctor could read each new star from
 * the change. At most once a month, also when the job is started twice.
 *
 * Come: approved and never counted. Gone: counted then, and not approved now, or not there any more. A review that went is counted as gone
 * once; one that was approved again comes back with the next step. Whoever takes a review back holds its row, so the count waits for them
 * or they find it counted, and it is gone with the next step (race N7).
 */
final class CountReviewsJob implements ShouldQueue
{
    use Queueable;

    /** Under the 90 seconds after which the queue would hand the job to a second worker. A doctor it did not come to waits for the next month. */
    public int $timeout = 80;

    public function __construct()
    {
        $this->onQueue(QueueName::Default);
    }

    public function handle(SettingsService $settings, Clock $clock): void
    {
        $least = $settings->int('reviews.group_size');
        $today = DhakaTime::date($clock->now());
        $doctors = DB::table('reviews')->select('doctor_id')->where('author_side', 'patient')->whereRaw("(status = 'approved') <> (counted_at IS NOT NULL)")
            ->union(DB::table('doctor_ratings')->select('doctor_id')->where('reviews', '>', 0))->pluck('doctor_id');
        foreach ($doctors as $doctorId) {
            rescue(fn () => DB::transaction(fn () => $this->count((string) $doctorId, $least, $today, $clock), 3));
        }
    }

    private function count(string $doctorId, int $least, string $today, Clock $clock): void
    {
        $moved = Review::query()->where('doctor_id', $doctorId)->where('author_side', 'patient')->whereRaw("(status = 'approved') <> (counted_at IS NOT NULL)")
            ->orderBy('id')->lockForUpdate()->get(['id', 'status']);
        $shown = DB::table('doctor_ratings')->where('doctor_id', $doctorId)->lockForUpdate()->first(['reviews', 'changed_on']);
        if ($shown !== null && substr($shown->changed_on, 0, 7) === substr($today, 0, 7)) {
            return;
        }
        $counted = fn () => Review::query()->where('doctor_id', $doctorId)->where('author_side', 'patient')->where('status', 'approved')->whereNotNull('counted_at');
        $come = $moved->where('status', 'approved');
        $gone = ($shown->reviews ?? 0) - $counted()->count();
        if ($come->count() + $gone < $least) {
            return;
        }

        $now = $clock->now();
        Review::query()->whereKey($come->modelKeys())->update(['counted_at' => $now]);
        Review::query()->whereKey($moved->where('status', '<>', 'approved')->modelKeys())->update(['counted_at' => null]);
        $sum = $counted()->toBase()->selectRaw('count(*) AS reviews, coalesce(sum(rating), 0) AS stars')->first();
        DB::table('doctor_ratings')->upsert([
            'doctor_id' => $doctorId, 'reviews' => (int) $sum?->reviews, 'stars' => (int) $sum?->stars, 'changed_on' => $today, 'created_at' => $now, 'updated_at' => $now,
        ], 'doctor_id', ['reviews', 'stars', 'changed_on', 'updated_at']);
    }
}
