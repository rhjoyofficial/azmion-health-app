<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Notify\Contracts\ReminderSource;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\NotificationLink;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Time for your medicine" (plan-WP-17 decision 37). plan() writes the next minutes into the clock of WP-15; stillWanted() is asked in the
 * minute it is due: the paper still counts, the reminder is on, the day is one of its days, and no serious note waits to be read.
 *
 * ASSUMPTION for the medical lead: the bell is for the person's own login; whoever has none is reminded through the managers of the family.
 * Several medicines at one moment are one bell, because the page behind it shows them all.
 */
final readonly class MedicineTimes implements ReminderSource, StillTrue
{
    /** Planned so far ahead, and so far back when the clock stood still for a moment. */
    private const int AHEAD_MINUTES = 15;

    private const int BACK_MINUTES = 10;

    private const int AT_ONCE = 500;

    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /** A reminder `r` of a version `v` that rings on `day.d`, whatever the hour. */
    private const string RINGS = <<<'SQL'
        r.is_active AND v.status = 'signed'
            AND medication_reminder_rings_on(r.starts_on, r.ends_on, r.step_days, r.week_days, r.month_day, day.d)
        SQL;

    public function __construct(private Clock $clock, private PersonSide $side) {}

    /** @return int how many bells were written */
    public function plan(): int
    {
        $due = $this->due();
        $sides = $this->side->ofMany(array_values(array_unique(array_column($due, 'person_id'))), Scope::Manage);
        $now = $this->clock->now()->format(self::MOMENT);
        $bells = [];
        foreach ($due as $row) {
            foreach ($sides[$row->person_id] ?? [] as $userId) {
                $bells[] = ['user_id' => $userId, 'person_id' => $row->person_id, 'template_key' => 'prescription.medicine_time', 'ref_type' => CourseReminders::REF, 'ref_id' => $row->id,
                    'fire_at' => $row->at, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now];
            }
        }
        $written = 0;
        foreach (array_chunk($bells, self::AT_ONCE) as $some) {
            // Written the round before: the database knows it by reminder, moment and login.
            $written += DB::table('scheduled_notifications')->insertOrIgnore($some);
        }

        return $written;
    }

    /** @return list<object{id: string, person_id: string, at: string}> one for each prescription and moment */
    private function due(): array
    {
        $now = $this->clock->now();
        // "Before food" can ring on the evening before, so tomorrow is looked at as well.
        $days = [DhakaTime::date($now->subDay()), DhakaTime::date($now), DhakaTime::date($now->addDay())];

        /** @var list<object{id: string, person_id: string, at: string}> $rows */
        $rows = DB::select('SELECT DISTINCT ON (i.version_id, bell.at) r.id, r.person_id, bell.at::text AS at
            FROM medication_reminders r
            CROSS JOIN (VALUES (?::date), (?::date), (?::date)) AS day (d)
            CROSS JOIN LATERAL unnest(r.times_local) AS t (time)
            CROSS JOIN LATERAL (SELECT ((day.d + t.time::time) AT TIME ZONE \'Asia/Dhaka\') - make_interval(mins => r.minutes_before) AS at) AS bell
            JOIN prescription_items i ON i.id = r.prescription_item_id
            JOIN prescription_versions v ON v.id = i.version_id
            WHERE '.self::RINGS.' AND r.ends_on >= ?::date AND r.starts_on <= ?::date AND bell.at > ?::timestamptz AND bell.at <= ?::timestamptz
                AND NOT EXISTS ('.WaitingLines::SQL.')
            ORDER BY i.version_id, bell.at, i.sort', [...$days, $days[0], $days[2],
            $now->subMinutes(self::BACK_MINUTES)->format(self::MOMENT), $now->addMinutes(self::AHEAD_MINUTES)->format(self::MOMENT)]);

        return $rows;
    }

    public function stillWanted(string $refId, string $userId): bool
    {
        $now = $this->clock->now();

        return DB::selectOne('SELECT 1 AS yes FROM medication_reminders r
            JOIN prescription_items i ON i.id = r.prescription_item_id JOIN prescription_versions v ON v.id = i.version_id
            CROSS JOIN (VALUES (?::date), (?::date)) AS day (d)
            WHERE r.id = ? AND '.self::RINGS.' AND NOT EXISTS ('.WaitingLines::SQL.') LIMIT 1',
            [DhakaTime::date($now), DhakaTime::date($now->addDay()), $refId], useReadPdo: false) !== null;
    }

    public function values(string $refId, string $userId): array
    {
        return ['person' => (string) DB::table('medication_reminders as r')->join('persons as p', 'p.id', '=', 'r.person_id')->where('r.id', $refId)->value('p.display_name')];
    }

    public function link(string $refId, string $userId): ?NotificationLink
    {
        $prescriptionId = DB::table('medication_reminders as r')->join('prescription_items as i', 'i.id', '=', 'r.prescription_item_id')
            ->join('prescription_versions as v', 'v.id', '=', 'i.version_id')->where('r.id', $refId)->value('v.prescription_id');

        return is_string($prescriptionId) ? new NotificationLink('prescription', $prescriptionId) : null;
    }

    /** It has no SMS today; if it ever gets one, the same question holds. */
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        return $this->stillWanted($id, '');
    }
}
