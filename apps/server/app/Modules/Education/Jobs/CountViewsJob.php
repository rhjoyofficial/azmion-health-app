<?php

declare(strict_types=1);

namespace App\Modules\Education\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Every night the views of the last days as one number a day for each video (plan-WP-23 decision 22): `daily_metrics`, metric `video_plays`,
 * the id of the video as its dimension. `play_count` is the sum of those days and not of the events, which are deleted after a time: the
 * number never shrinks. A day is written whole each time, so a second count gives the same number, and a night that was missed is made good.
 */
final class CountViewsJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const string METRIC = 'video_plays';

    /** So many days back, the last one that is over first: the job may miss a weekend. */
    private const int DAYS = 4;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct()
    {
        $this->onQueue(QueueName::Media);
    }

    public function handle(Clock $clock): void
    {
        $today = DhakaTime::toDhaka($clock->now());
        for ($back = 1; $back <= self::DAYS; $back++) {
            $this->day(DhakaTime::date($today->subDays($back)));
        }
    }

    private function day(string $day): void
    {
        DB::transaction(function () use ($day): void {
            DB::statement(<<<'SQL'
                INSERT INTO daily_metrics (day, metric, dimension, value)
                SELECT ?::date, 'video_plays', video_id::text, count(*) FROM health_video_events
                 WHERE event = 'play' AND occurred_at >= ? AND occurred_at < ? GROUP BY video_id
                ON CONFLICT (day, metric, dimension) DO UPDATE SET value = excluded.value, updated_at = now() WHERE daily_metrics.value <> excluded.value
                SQL, [$day, DhakaTime::dayStart($day), DhakaTime::dayEnd($day)]);
            // `updated_at` stays: a view makes no open page of the video old.
            DB::statement(<<<'SQL'
                UPDATE health_videos v SET play_count = s.total
                  FROM (SELECT m.dimension::uuid AS id, sum(m.value) AS total FROM daily_metrics m
                         WHERE m.metric = 'video_plays' AND m.dimension IN (SELECT dimension FROM daily_metrics WHERE day = ?::date AND metric = 'video_plays')
                         GROUP BY m.dimension) s
                 WHERE v.id = s.id AND v.play_count <> s.total
                SQL, [$day]);
        });
    }
}
