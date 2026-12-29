<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Interventions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The one place that says whether the yes to the consult still stands (plan-WP-19 decision 16). Its text speaks of "this doctor", so it does
 * not go along when another doctor takes the consult: until the patient's side says yes again, the new doctor sees the time, the first name
 * and the age, and no form, no voice note and no history. The form, the history and the door of the call (WP-16) all ask here.
 *
 * A booking that was never given to another doctor holds: what the way into the call needs besides is the question of WP-16.
 */
final class ConsentHolds
{
    public function __construct(private readonly Interventions $interventions, private readonly ConsultFacts $consults) {}

    public function for(Booking $booking): bool
    {
        return $this->ofMany([$booking->id])[$booking->id];
    }

    /**
     * @param  list<string>  $bookingIds
     * @return array<string, bool> by booking id
     */
    public function ofMany(array $bookingIds): array
    {
        $passedAt = $this->interventions->lastPassOf($bookingIds);
        $holds = array_fill_keys($bookingIds, true);
        if ($passedAt === []) {
            return $holds;
        }
        $consults = $this->consults->ofMany(array_keys($passedAt));
        $said = DB::table('consent_records')->whereIn('id', array_values(array_filter(array_column($consults, 'consentRecordId'))))->pluck('recorded_at', 'id')->all();
        foreach ($passedAt as $bookingId => $at) {
            $yes = $said[$consults[$bookingId]['consentRecordId'] ?? ''] ?? null;
            $holds[$bookingId] = is_string($yes) && CarbonImmutable::parse($yes)->greaterThan($at);
        }

        return $holds;
    }
}
