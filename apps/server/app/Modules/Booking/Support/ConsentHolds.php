<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Does the yes to this consult still count (plan-WP-19 decision 16)? Its text says "a consult with this doctor" and "the doctor sees my
 * health information". So after the booking was passed to another doctor it is asked again, and until then the new doctor reads
 * nothing. The gate of a call, the token, "Start" and the reading of the record ask here and nowhere else.
 *
 * WP-19 writes the passes; it reads `booking_interventions` of the DoctorPortal by its columns, as that module has no class for it yet.
 */
final class ConsentHolds
{
    /** A pass that was made: at once, or after the patient said yes to the dearer doctor. */
    private const array MADE = ['not_needed', 'accepted'];

    public function __construct(private readonly Clock $clock) {}

    /** Is there a consent, and is it younger than the last pass? */
    public function holds(string $bookingId, ?string $consentRecordId): bool
    {
        return $consentRecordId !== null && ! $this->mustBeAskedAgain($bookingId, $consentRecordId);
    }

    /** Was the booking passed on since this consent (or since it was booked without one)? */
    public function mustBeAskedAgain(string $bookingId, ?string $consentRecordId): bool
    {
        $passed = $this->passedAt($bookingId);
        if ($passed === null) {
            return false;
        }
        $given = $consentRecordId === null ? null : DB::table('consent_records')->where('id', $consentRecordId)->value('recorded_at');

        return ! is_string($given) || CarbonImmutable::parse($given)->lessThan($passed);
    }

    /** The patient has not answered yet whether another doctor may take over: until then no call begins. */
    public function passIsOffered(string $bookingId): bool
    {
        return DB::table('booking_interventions')->where('booking_id', $bookingId)->where('action', 'pass')->where('patient_decision', 'pending')
            ->where('decision_due_at', '>', $this->clock->now())->exists();
    }

    private function passedAt(string $bookingId): ?CarbonImmutable
    {
        $at = DB::table('booking_interventions')->where('booking_id', $bookingId)->where('action', 'pass')->whereIn('patient_decision', self::MADE)
            ->max(DB::raw('coalesce(decided_at, created_at)'));

        return is_string($at) ? CarbonImmutable::parse($at) : null;
    }
}
