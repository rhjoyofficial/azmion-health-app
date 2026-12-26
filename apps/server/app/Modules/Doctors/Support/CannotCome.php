<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\ExceptionKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "The doctor of this booked time cannot come" (plan-WP-12 decision 31), decided for each time by its cause and never by the
 * mark of the reconcile: that mark (`release_to`) also stands when the length, a price or the speciality changed or the doctor
 * was hidden, and then the consult takes place.
 *
 * No: the doctor may not practise any more (suspended, left, erased, registration ended), the registration ends before the
 * Dhaka day of the time, or a leave or a block of the staff touches it. Everything else is yes, a break and an edited plan
 * included. A locked login can come: a lock is often a lost phone and over in an hour.
 */
final class CannotCome
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * Those of these times whose doctor cannot come.
     *
     * @param  list<string>  $slotIds
     * @return list<string>
     */
    public function among(array $slotIds): array
    {
        if ($slotIds === []) {
            return [];
        }
        $rows = DB::select(<<<'SQL'
            SELECT s.id FROM slots s JOIN doctors d ON d.id = s.doctor_id
             WHERE s.id = ANY (?::uuid[])
               AND (d.status <> ? OR d.erased_at IS NOT NULL OR d.credentials_valid_until IS NULL
                    OR d.credentials_valid_until < greatest(?::date, (s.starts_at AT TIME ZONE 'Asia/Dhaka')::date)
                    OR EXISTS (SELECT 1 FROM schedule_exceptions e
                                WHERE e.doctor_id = s.doctor_id AND e.kind IN (?, ?) AND e.starts_at < s.ends_at AND e.ends_at > s.starts_at))
             ORDER BY s.starts_at, s.id
            SQL, [PgArray::literal($slotIds), DoctorStatus::Approved->value, DhakaTime::date($this->clock->now()), ExceptionKind::Leave->value, ExceptionKind::Blocked->value]);

        return array_column($rows, 'id');
    }

    public function is(string $slotId): bool
    {
        return $this->among([$slotId]) !== [];
    }

    /**
     * The times patients hold that no longer fit the plan of their doctor: the candidates, soonest first (`slots_unkept_index`).
     * Whether the doctor can come is asked with among().
     *
     * @return list<string>
     */
    public function candidates(CarbonImmutable $from, int $limit = 500): array
    {
        return array_values(DB::table('slots')->whereRaw("status IN ('held','booked') AND release_to <> 'open'")
            ->whereRaw('starts_at > ?::timestamptz', [FreeSlots::text($from)])->orderBy('starts_at')->orderBy('id')->limit($limit)->pluck('id')->map(strval(...))->all());
    }
}
