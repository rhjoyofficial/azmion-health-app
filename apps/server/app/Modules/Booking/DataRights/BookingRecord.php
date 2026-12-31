<?php

declare(strict_types=1);

namespace App\Modules\Booking\DataRights;

use App\Core\DataRights\HealthRecord\HealthRecordEnding;
use App\Core\DataRights\HealthRecord\HealthRecordPart;
use App\Modules\Booking\Events\VisitWordsPurged;
use App\Modules\DoctorPortal\Support\Interventions;
use Illuminate\Support\Facades\DB;

/**
 * What was told before a visit, the danger signs that were ticked and the referrals. The booking stays with its times and its money: the
 * ledger, the earnings of the doctor and the statistics count it.
 */
final readonly class BookingRecord implements HealthRecordPart
{
    private const string OF_BOOKINGS = 'booking_id IN (SELECT id FROM bookings WHERE person_id = ?)';

    private const string OF_CONSULTS = 'from_consult_id IN (SELECT id FROM consults WHERE person_id = ?)';

    public function __construct(private Interventions $interventions) {}

    public function order(): int
    {
        return 10;
    }

    public function rows(): array
    {
        return [
            'intake_forms forms JOIN bookings visit ON visit.id = forms.booking_id WHERE visit.person_id = persons.id',
            'voice_notes notes JOIN bookings visit ON visit.id = notes.booking_id WHERE visit.person_id = persons.id',
            'danger_sign_checks signs WHERE signs.person_id = persons.id',
            'referrals sent JOIN consults sender ON sender.id = sent.from_consult_id WHERE sender.person_id = persons.id',
            'bookings visit WHERE visit.person_id = persons.id AND visit.cancel_reason IS NOT NULL',
        ];
    }

    public function end(HealthRecordEnding $ending): void
    {
        $person = $ending->personId;
        $told = DB::table('bookings')->where('person_id', $person)
            ->where(static fn ($words) => $words->whereExists(DB::table('intake_forms')->selectRaw('1')->whereColumn('intake_forms.booking_id', 'bookings.id'))
                ->orWhereExists(DB::table('voice_notes')->selectRaw('1')->whereColumn('voice_notes.booking_id', 'bookings.id')))->pluck('id')->map(strval(...))->all();

        $ending->empty('bookings', 'critical_alert_id = NULL, danger_check_id = NULL, cancel_reason = NULL',
            'person_id = ? AND num_nonnulls(critical_alert_id, danger_check_id, cancel_reason) > 0', [$person]);
        $ending->empty('no_show_records', 'override_reason = ?', 'override_reason <> ? AND '.self::OF_BOOKINGS, [HealthRecordEnding::ERASED, HealthRecordEnding::ERASED, $person]);
        $this->interventions->forgetReasons($person);
        $ending->delete('intake_forms', self::OF_BOOKINGS);
        $ending->delete('voice_notes', self::OF_BOOKINGS, files: ['file_id']);
        $ending->delete('referrals', self::OF_CONSULTS);
        $ending->delete('danger_sign_checks', 'person_id = ?');

        // Whatever was written from these words (the brief for the doctor) goes too.
        DB::afterCommit(static function () use ($told): void {
            foreach ($told as $bookingId) {
                rescue(static fn () => VisitWordsPurged::dispatch($bookingId));
            }
        });
    }
}
