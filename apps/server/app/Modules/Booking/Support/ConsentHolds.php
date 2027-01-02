<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Time\Clock;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Interventions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one place that says whether the yes to the consult still counts (plan-WP-19 decision 16). Its text says "a consult with this doctor"
 * and "the doctor sees my health information", so it does not go along when another doctor takes the consult: until the patient's side says
 * yes again, the new doctor sees the time, the first name and the age, and no form, no voice note and no history. The form, the history, the
 * messages, the gate of a call, its token and "Start" ask here and nowhere else.
 *
 * What counts is the moment in which the doctor passed the booking on. The yes to a dearer doctor is given with the answer to the offer, so
 * it is older than the money that lets the pass happen; while an offer waits, no other yes can be given (GiveBookingConsent).
 */
final class ConsentHolds
{
    public function __construct(private readonly Interventions $interventions, private readonly ConsultFacts $consults, private readonly Clock $clock) {}

    /**
     * May the doctor whom the booking has now read? NOT "has the patient agreed": a booking that was never passed on holds without a yes too,
     * but for the two in withoutYes(). Who wants to say that the patient agreed asks holds() with the evidence.
     */
    public function for(Booking $booking): bool
    {
        return $this->forId($booking->id);
    }

    /** The question of for(), for who has no booking in the hand. */
    public function forId(string $bookingId): bool
    {
        return $this->ofMany([$bookingId])[$bookingId];
    }

    /**
     * @param  list<string>  $bookingIds
     * @return array<string, bool> by booking id
     */
    public function ofMany(array $bookingIds): array
    {
        $passedAt = $this->interventions->lastPassOf($bookingIds);
        $holds = array_fill_keys($bookingIds, true);
        foreach (self::withoutYes($bookingIds) as $bookingId) {
            $holds[$bookingId] = false;
        }
        if ($passedAt === []) {
            return $holds;
        }
        $consults = $this->consults->ofMany(array_keys($passedAt));
        $said = self::saidAt(array_values(array_filter(array_column($consults, 'consentRecordId'))));
        foreach ($passedAt as $bookingId => $at) {
            $holds[$bookingId] = $holds[$bookingId] && self::isYounger($said[$consults[$bookingId]['consentRecordId'] ?? ''] ?? null, $at);
        }

        return $holds;
    }

    /**
     * Nobody said yes yet, and the doctor reads nothing before it: the call after a dangerous value, whose doctor the patient did not choose
     * (plan-WP-19 decision 21), and a booking made beside a health worker, who cannot say yes for the patient (decision of 2 Jan 2027).
     *
     * @param  list<string>  $bookingIds
     * @return list<string>
     */
    private static function withoutYes(array $bookingIds): array
    {
        return array_values(DB::table('bookings as b')->leftJoin('consults as c', 'c.booking_id', '=', 'b.id')->whereIn('b.id', $bookingIds)
            ->where(static fn (Builder $either) => $either->where('b.kind', BookingKind::AlertFollowup->value)->orWhereNotNull('b.assisted_by_user_id'))->whereNull('c.consent_record_id')->pluck('b.id')->map(strval(...))->all());
    }

    /** For the call: is there a consent, and is it younger than the last pass? */
    public function holds(string $bookingId, ?string $consentRecordId): bool
    {
        return $consentRecordId !== null && ! $this->mustBeAskedAgain($bookingId, $consentRecordId);
    }

    /** Was the booking passed on since this consent (or since it was booked without one)? */
    public function mustBeAskedAgain(string $bookingId, ?string $consentRecordId): bool
    {
        $passedAt = $this->interventions->lastPassOf([$bookingId])[$bookingId] ?? null;

        return $passedAt !== null && ! self::isYounger($consentRecordId === null ? null : self::saidAt([$consentRecordId])[$consentRecordId] ?? null, $passedAt);
    }

    /** The patient has not answered yet whether another doctor may take over: until then no call begins. */
    public function passIsOffered(string $bookingId): bool
    {
        return $this->interventions->pendingOf($bookingId)?->decisionDueAt?->greaterThan($this->clock->now()) === true;
    }

    /**
     * @param  list<string>  $recordIds
     * @return array<string, string> by the id of the evidence
     */
    private static function saidAt(array $recordIds): array
    {
        return DB::table('consent_records')->whereIn('id', $recordIds)->pluck('recorded_at', 'id')->map(strval(...))->all();
    }

    private static function isYounger(?string $yes, CarbonImmutable $passedAt): bool
    {
        return $yes !== null && CarbonImmutable::parse($yes)->greaterThan($passedAt);
    }
}
