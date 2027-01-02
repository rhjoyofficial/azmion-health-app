<?php

declare(strict_types=1);

namespace App\Modules\Booking\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\DataRights\PersonDataSection;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Interventions;
use Illuminate\Support\Facades\DB;

/**
 * `booking.bookings` (plan-WP-12 decision 48): the bookings of a person in the copy of their data (BookingCopy) and at a deletion.
 *
 * A deletion keeps them: they are part of the health record, which has its own years. The form and the recording go when those
 * years are over (HealthRecordRule), so the outcome names their last day. Only the words the office typed when it
 * cancelled go now: nobody is treated by them, and a name may stand in them.
 */
final class BookingSection implements PersonDataSection
{
    public const string KEY = 'booking.bookings';

    /** What stands in place of the words of the office: a no-show that was changed keeps a reason (no_show_records_override_check). */
    private const string ERASED = '(erased text)';

    private const string RECORD = 'part of the health record, '.HealthRecordYears::RULE.', plan-WP-12 decision 48';

    /** Who of our people helped the patient, and when: it says nothing of an illness, and a complaint may ask for it. */
    private const string OURS = 'a record of our own work, retention.operations.years, plan-WP-24 decision 22';

    public function __construct(private readonly BookingCopy $copy, private readonly HealthRecordYears $years, private readonly Interventions $interventions, private readonly ConsultFacts $consults) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['bookings', 'booking_status_history', 'booking_moves', 'booking_interventions', 'danger_sign_checks', 'intake_forms', 'voice_notes', 'queue_entries', 'no_show_records', 'referrals', 'assist_sessions'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $this->copy->write(self::KEY, $personId, $bundle);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $words = ErasureLog::anonymise($ctx, 'bookings', 'UPDATE bookings SET cancel_reason = NULL WHERE person_id = ? AND cancel_reason IS NOT NULL RETURNING id', [$personId]);
        $reasons = $this->interventions->forgetReasons($personId);
        ErasureLog::write($ctx, 'booking_interventions', $reasons, 'anonymised');
        $missed = ErasureLog::anonymise($ctx, 'no_show_records', <<<'SQL'
            UPDATE no_show_records SET override_reason = ? WHERE override_reason <> ? AND booking_id IN (SELECT id FROM bookings WHERE person_id = ?) RETURNING id
            SQL, [self::ERASED, self::ERASED, $personId]);
        $lastDay = $this->years->endFor($personId);
        $until = 'kept until '.($lastDay === null ? 'the years are over' : DhakaTime::date($lastDay)).', later if the health record grows or a legal hold stands: '.self::RECORD;
        $ofBookings = fn (string $table): int => DB::table($table)->whereIn('booking_id', DB::table('bookings')->select('id')->where('person_id', $personId))->count();

        return (new ErasureReport)
            ->anonymised('bookings', $words, ['cancel_reason'])
            ->kept('bookings', DB::table('bookings')->where('person_id', $personId)->count(), self::RECORD)
            ->kept('booking_status_history', $ofBookings('booking_status_history'), self::RECORD)
            ->kept('booking_moves', $ofBookings('booking_moves'), self::RECORD)
            ->anonymised('booking_interventions', count($reasons), ['reason'])
            ->kept('booking_interventions', $ofBookings('booking_interventions'), self::RECORD)
            ->kept('danger_sign_checks', DB::table('danger_sign_checks')->where('person_id', $personId)->count(), self::RECORD)
            ->kept('queue_entries', $ofBookings('queue_entries'), self::RECORD)
            ->anonymised('no_show_records', $missed, ['override_reason'])
            ->kept('no_show_records', $ofBookings('no_show_records'), self::RECORD)
            ->kept('referrals', DB::table('referrals')->whereIn('from_consult_id', $this->consults->idsOf($personId))->count(), self::RECORD)
            ->kept('assist_sessions', DB::table('assist_sessions')->where('person_id', $personId)->count(), self::OURS)
            ->kept('intake_forms', $ofBookings('intake_forms'), $until)
            ->kept('voice_notes', $ofBookings('voice_notes'), $until);
    }
}
