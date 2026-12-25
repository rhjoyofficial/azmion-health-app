<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Which slots a doctor's calendar asks for (plan-WP-11 decision 33), as one SQL statement that fills the temporary table
 * `wanted_slots`. ReconcileSlots makes `slots` equal to it; a preview may read it. The table belongs to the database
 * session, holds one doctor at a time and is empty again after the transaction.
 *
 * For each Dhaka day up to $toDay or the end of the registration, whichever comes first (a doctor with no verified
 * registration gets no slot at all):
 * - every block of the weekly plan valid that day gives `start + k * minutes` while the slot still ends by the block's end;
 *   an extra-hours exception gives its own times;
 * - a wall-clock time becomes a moment through the time zone database, never by adding six hours;
 * - the speciality is written down (the block's, else the doctor's primary now), and only the modes with a live `scheduled`
 *   fee for that doctor and speciality are kept; a slot with no such mode is not wanted, and neither is one of a speciality
 *   that is switched off, the primary or another one (R12), or that is not one of the doctor's own;
 * - gone are: times that are not after $now, a slot that would run past the last day of the registration, times inside a
 *   leave, a break or a staff block, times inside a live shift of the doctor (RT-27);
 * - if two rows still overlap (only a clock change can do that) the first one stays: weekly plan before extra hours, then
 *   the earlier start.
 *
 * $now and the days come from the Clock, never from SQL now(). SlotMath is the same rule in PHP, for the tests.
 */
final class SlotRule
{
    public const string TABLE = 'wanted_slots';

    /**
     * Fills the table for one doctor and the Dhaka days $fromDay to $toDay ("YYYY-MM-DD", both included); the number of rows.
     * Call it under the doctor's calendar lock, or what it reads may be changing.
     */
    public static function wanted(string $doctorId, string $fromDay, string $toDay, CarbonImmutable $now): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('SlotRule::wanted() must run inside the transaction that reads its table.');
        }

        // The primary key is also what makes the EXISTS of the reconcile a lookup.
        DB::statement(<<<'SQL'
            CREATE TEMPORARY TABLE IF NOT EXISTS wanted_slots (
                starts_at timestamptz(6) PRIMARY KEY,
                ends_at timestamptz(6) NOT NULL,
                modes text[] NOT NULL,
                speciality_id uuid NOT NULL,
                template_id uuid NULL
            ) ON COMMIT DELETE ROWS
            SQL);
        DB::delete('DELETE FROM wanted_slots');

        $fromDay = max($fromDay, DhakaTime::date($now));

        return DB::affectingStatement(self::RULE, [
            $now->format('Y-m-d H:i:s.uP'),
            $fromDay,
            $toDay,
            DhakaTime::dayStart($fromDay)->format('Y-m-d H:i:sP'),
            DhakaTime::dayEnd($toDay)->format('Y-m-d H:i:sP'),
            $doctorId,
        ]);
    }

    private const string RULE = <<<'SQL'
        INSERT INTO wanted_slots (starts_at, ends_at, modes, speciality_id, template_id)
        WITH ask AS (
            SELECT d.id AS doctor_id, a.now, a.from_day, least(a.to_day, d.credentials_valid_until) AS last_day, a.from_at, a.to_at,
                   (d.credentials_valid_until + 1)::timestamp AT TIME ZONE 'Asia/Dhaka' AS registration_ends_at,
                   (SELECT l.speciality_id FROM doctor_specialities l WHERE l.doctor_id = d.id AND l.is_primary) AS primary_speciality_id
              FROM (SELECT ?::timestamptz AS now, ?::date AS from_day, ?::date AS to_day, ?::timestamptz AS from_at, ?::timestamptz AS to_at) a,
                   doctors d
             WHERE d.id = ?::uuid AND d.credentials_valid_until IS NOT NULL
        ),
        -- What each block and each extra-hours exception offers: one speciality, and only the modes that have a price now.
        -- Materialized, so the prices are asked once for each block and not once for each time.
        source AS MATERIALIZED (
            SELECT h.rank, h.id, h.slot_minutes, h.speciality_id, priced.modes
              FROM ask
             CROSS JOIN LATERAL (
                SELECT 0 AS rank, t.id, t.slot_minutes, coalesce(t.speciality_id, ask.primary_speciality_id) AS speciality_id, t.modes
                  FROM schedule_templates t WHERE t.doctor_id = ask.doctor_id
                UNION ALL
                SELECT 1, e.id, e.slot_minutes, coalesce(e.speciality_id, ask.primary_speciality_id), e.modes
                  FROM schedule_exceptions e WHERE e.doctor_id = ask.doctor_id AND e.kind = 'extra_hours' AND e.ends_at > ask.now
             ) h
             CROSS JOIN LATERAL (
                SELECT array_agg(m.mode ORDER BY m.mode) AS modes
                  FROM unnest(h.modes) AS m (mode)
                 WHERE EXISTS (SELECT 1 FROM fee_schedules f
                                WHERE f.speciality_id = h.speciality_id AND f.booking_kind = 'scheduled' AND f.mode = m.mode
                                  AND (f.doctor_id IS NULL OR f.doctor_id = ask.doctor_id)
                                  AND f.valid_from <= ask.now AND (f.valid_to IS NULL OR f.valid_to > ask.now))
             ) priced
             WHERE priced.modes IS NOT NULL
               AND EXISTS (SELECT 1 FROM specialities sp WHERE sp.id = h.speciality_id AND sp.is_active)
               AND EXISTS (SELECT 1 FROM doctor_specialities l WHERE l.doctor_id = ask.doctor_id AND l.speciality_id = h.speciality_id)
        ),
        moment AS (
            SELECT t.id, (day.d + t.start_time + k.k * make_interval(mins => t.slot_minutes)) AT TIME ZONE 'Asia/Dhaka' AS starts_at
              FROM ask
              JOIN schedule_templates t ON t.doctor_id = ask.doctor_id
             CROSS JOIN LATERAL generate_series(greatest(ask.from_day, t.valid_from)::timestamp,
                                                least(ask.last_day, t.valid_to)::timestamp, interval '1 day') AS day (d)
             CROSS JOIN LATERAL generate_series(0, extract(epoch FROM t.end_time - t.start_time)::int / 60 / t.slot_minutes - 1) AS k (k)
             WHERE extract(isodow FROM day.d) = t.weekday
            UNION ALL
            SELECT e.id, e.starts_at + k.k * make_interval(mins => e.slot_minutes)
              FROM ask
              JOIN schedule_exceptions e ON e.doctor_id = ask.doctor_id AND e.kind = 'extra_hours' AND e.ends_at > ask.now
             CROSS JOIN LATERAL generate_series(0, floor(extract(epoch FROM e.ends_at - e.starts_at) / 60 / e.slot_minutes)::int - 1) AS k (k)
        ),
        closed AS MATERIALIZED (
            SELECT e.starts_at, e.ends_at
              FROM ask JOIN schedule_exceptions e ON e.doctor_id = ask.doctor_id AND e.kind <> 'extra_hours' AND e.ends_at > ask.now
            UNION ALL
            SELECT s.starts_at, s.ends_at
              FROM ask JOIN duty_shift_members m ON m.doctor_id = ask.doctor_id JOIN duty_shifts s ON s.id = m.duty_shift_id
             WHERE s.published_at IS NOT NULL AND s.status IN ('planned','active') AND s.ends_at > ask.now
               AND m.checked_out_at IS NULL -- an ended seat holds the doctor no longer (ShiftSeats)
        ),
        candidate AS MATERIALIZED (
            SELECT source.rank, source.id, moment.starts_at, moment.starts_at + make_interval(mins => source.slot_minutes) AS ends_at,
                   source.modes, source.speciality_id
              FROM ask, moment JOIN source ON source.id = moment.id
             WHERE moment.starts_at > ask.now AND moment.starts_at >= ask.from_at AND moment.starts_at < ask.to_at
               AND moment.starts_at + make_interval(mins => source.slot_minutes) <= ask.registration_ends_at
               AND NOT EXISTS (SELECT 1 FROM closed c
                                WHERE c.starts_at < moment.starts_at + make_interval(mins => source.slot_minutes) AND c.ends_at > moment.starts_at)
        ),
        ranked AS (
            -- The latest end of the rows of the same rank that come first: an overlap when it is after this start.
            SELECT candidate.*, max(ends_at) OVER (PARTITION BY rank ORDER BY starts_at, id
                                                   ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS taken_until
              FROM candidate
        )
        SELECT r.starts_at, r.ends_at, r.modes, r.speciality_id, CASE WHEN r.rank = 0 THEN r.id END
          FROM ranked r
         WHERE (r.taken_until IS NULL OR r.taken_until <= r.starts_at)
           AND (r.rank = 0 OR NOT EXISTS (SELECT 1 FROM candidate p WHERE p.rank = 0 AND p.starts_at < r.ends_at AND p.ends_at > r.starts_at))
        SQL;
}
