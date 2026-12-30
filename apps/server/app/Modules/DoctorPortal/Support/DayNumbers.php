<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Time\DhakaTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * What the doctors did on one day of Bangladesh, counted from the rows themselves (plan-WP-19 decision 25): one question for all of them,
 * or for one. A consult counts on the day its call ended, once it is closed with a prescription or without one that was not needed; a star
 * on the day it was approved; a missed visit when nobody of the office said that it was none.
 */
final class DayNumbers
{
    private const string COUNTED = <<<'SQL'
        WITH day AS (SELECT ?::timestamptz AS begins, ?::timestamptz AS ends, ?::uuid AS doctor_id),
        done AS (
            SELECT consults.doctor_id, count(*) AS consults,
                avg(greatest(0, extract(epoch FROM consults.started_at - coalesce(queue_entries.entered_at, bookings.scheduled_start)))) AS wait_s,
                avg(extract(epoch FROM consults.ended_at - consults.started_at)) AS duration_s
            FROM day JOIN consults ON consults.ended_at >= day.begins AND consults.ended_at < day.ends AND (day.doctor_id IS NULL OR consults.doctor_id = day.doctor_id)
            JOIN bookings ON bookings.id = consults.booking_id
            LEFT JOIN queue_entries ON queue_entries.booking_id = consults.booking_id
            WHERE consults.status = 'closed' AND consults.close_kind IN ('signed', 'no_prescription')
            GROUP BY consults.doctor_id
        ),
        missed AS (
            SELECT bookings.doctor_id, count(*) AS no_shows
            FROM day JOIN no_show_records ON no_show_records.party = 'patient' AND no_show_records.detected_at >= day.begins AND no_show_records.detected_at < day.ends
            JOIN bookings ON bookings.id = no_show_records.booking_id AND (day.doctor_id IS NULL OR bookings.doctor_id = day.doctor_id)
            WHERE no_show_records.overridden_at IS NULL AND bookings.doctor_id IS NOT NULL
            GROUP BY bookings.doctor_id
        ),
        stars AS (
            SELECT consults.doctor_id, count(*) AS rating_count, sum(reviews.rating) AS rating_sum
            FROM day JOIN reviews ON reviews.rating IS NOT NULL AND reviews.status = 'approved' AND reviews.moderated_at >= day.begins AND reviews.moderated_at < day.ends
            JOIN consults ON consults.id = reviews.consult_id AND (day.doctor_id IS NULL OR consults.doctor_id = day.doctor_id)
            WHERE consults.doctor_id IS NOT NULL
            GROUP BY consults.doctor_id
        ),
        earned AS (
            SELECT doctor_earnings.doctor_id, sum(doctor_earnings.share_taka - doctor_earnings.clawed_back_taka) AS taka
            FROM day JOIN doctor_earnings ON doctor_earnings.earned_at >= day.begins AND doctor_earnings.earned_at < day.ends
                AND (day.doctor_id IS NULL OR doctor_earnings.doctor_id = day.doctor_id)
            GROUP BY doctor_earnings.doctor_id
        ),
        counted AS (
            SELECT doctors.id AS doctor_id, coalesce(done.consults, 0) AS consults, round(done.wait_s) AS avg_wait_s, round(done.duration_s) AS avg_duration_s,
                coalesce(missed.no_shows, 0) AS no_shows, coalesce(stars.rating_count, 0) AS rating_count, coalesce(stars.rating_sum, 0) AS rating_sum,
                coalesce(earned.taka, 0) AS earnings_taka
            FROM doctors
            LEFT JOIN done ON done.doctor_id = doctors.id
            LEFT JOIN missed ON missed.doctor_id = doctors.id
            LEFT JOIN stars ON stars.doctor_id = doctors.id
            LEFT JOIN earned ON earned.doctor_id = doctors.id
            WHERE num_nonnulls(done.doctor_id, missed.doctor_id, stars.doctor_id, earned.doctor_id) > 0
        )
        SQL;

    /** One doctor on a day that is not over yet. */
    public function of(string $doctorId, CarbonInterface $moment): object
    {
        return DB::selectOne(self::COUNTED.' SELECT * FROM counted', self::day(DhakaTime::date($moment), $doctorId))
            ?? (object) ['consults' => 0, 'avg_wait_s' => null, 'avg_duration_s' => null, 'no_shows' => 0, 'rating_count' => 0, 'rating_sum' => 0];
    }

    /** Writes a day anew for every doctor who has something on it, and corrects a row of before that has nothing any more. */
    public function store(string $day): void
    {
        DB::transaction(function () use ($day): void {
            DB::statement(self::COUNTED.<<<'SQL'
                 INSERT INTO doctor_daily_stats (doctor_id, day, consults, avg_wait_s, avg_duration_s, no_shows, rating_count, rating_sum, earnings_taka)
                SELECT doctor_id, ?::date, consults, avg_wait_s, avg_duration_s, no_shows, rating_count, rating_sum, earnings_taka FROM counted
                UNION ALL
                SELECT doctor_id, day, 0, NULL, NULL, 0, 0, 0, 0 FROM doctor_daily_stats
                WHERE day = ?::date AND doctor_id NOT IN (SELECT doctor_id FROM counted)
                ON CONFLICT (doctor_id, day) DO UPDATE SET consults = excluded.consults, avg_wait_s = excluded.avg_wait_s, avg_duration_s = excluded.avg_duration_s,
                    no_shows = excluded.no_shows, rating_count = excluded.rating_count, rating_sum = excluded.rating_sum, earnings_taka = excluded.earnings_taka, updated_at = now()
                SQL, [...self::day($day, null), $day, $day]);
        }, 3);
    }

    /** @return array{0: string, 1: string, 2: string|null} */
    private static function day(string $day, ?string $doctorId): array
    {
        return [DhakaTime::dayStart($day)->format('Y-m-d H:i:sP'), DhakaTime::dayEnd($day)->format('Y-m-d H:i:sP'), $doctorId];
    }
}
