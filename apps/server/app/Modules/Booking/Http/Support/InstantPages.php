<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\DangerGate;
use App\Modules\Booking\Support\GpSpeciality;
use App\Modules\Booking\Support\InstantDesk;
use App\Modules\Booking\Support\QueuePlace;
use App\Modules\Booking\Support\RunningInstant;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Support\Actions\EmergencyHelp;

/** The props of `patient/instant/start` and `patient/instant/wait` (types/queue-pages.d.ts). They only show: JoinQueue asks everything again. */
final class InstantPages
{
    public function __construct(
        private readonly BookingAccess $access,
        private readonly BookingParts $parts,
        private readonly BookingWay $way,
        private readonly PaymentDoor $payments,
        private readonly ConsentStatus $consents,
        private readonly DangerGate $gate,
        private readonly InstantDesk $desk,
        private readonly FeeLookup $fees,
        private readonly RunningInstant $running,
        private readonly BookedWith $with,
        private readonly EmergencyHelp $help,
        private readonly CallDoor $call,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> InstantStartPage */
    public function start(User $viewer, string $personId): array
    {
        $basis = $this->access->side($viewer, $personId);
        $area = $this->way->area($personId);
        $clear = $this->gate->clearCheck($personId, $viewer->id);
        $urgent = $clear === null ? $this->gate->urgentCheck($personId, $viewer->id) : null;
        $mustAnswer = $urgent === null && $this->gate->isDue($personId, $viewer->id);
        $state = $this->desk->state($urgent === null ? 0 : InstantDesk::DANGER, $viewer->id, $personId);
        $modes = $this->modes();
        $termsWait = ! $this->consents->isCurrentFor($personId);
        // Only the person and the family manager agree to the terms, as on the first page of a booking.
        $mayAgree = in_array($basis, [PersonBasis::Own, PersonBasis::FamilyManager], true);
        $running = $this->running->of($personId);
        $isOpen = $this->payments->isOpen();
        $mayJoin = $isOpen && $state->isOpen() && $modes !== [] && $area === 'covered' && ! $termsWait && ! $mustAnswer && $running === null;

        return [
            'barName' => $this->parts->nameInBar($basis, $personId),
            'state' => $state->word,
            'waitMinutes' => $state->waitMinutes,
            'opensAt' => $state->opensAt?->toIso8601ZuluString(),
            'bookingOpen' => $isOpen,
            'coverage' => $area,
            'outsideText' => $area === 'not_covered' ? $this->way->outsideText() : null,
            'profileUrl' => $this->way->profileUrl($viewer, $personId, $basis),
            'consentUrl' => $termsWait && $mayAgree ? "/app/people/{$personId}/consents/renew" : null,
            'consentWaits' => $termsWait && ! $mayAgree ? Words::get('booking.consent_waits') : null,
            'modes' => $modes,
            'dangerUrl' => $mustAnswer ? BookingWay::start($personId, to: BookingWay::TO_INSTANT) : null,
            'dangerCheckId' => ($clear ?? $urgent)?->id,
            'isUrgent' => $urgent !== null,
            'joinUrl' => $mayJoin ? BookingWay::instant($personId) : null,
            'runningUrl' => $running !== null && $this->access->sees($viewer, $running) ? RunningInstant::address($running) : null,
            'bookUrl' => BookingWay::start($personId),
            'emergencyUrl' => $this->parts->emergencyUrl($personId),
            'help' => $this->help->handle($this->access->homeArea($viewer, $personId)),
        ];
    }

    /** @return array<string, mixed> InstantWaitPage */
    public function wait(User $viewer, QueuePlace $place): array
    {
        $booking = $place->booking;
        $personId = $booking->person_id;
        $basis = $this->access->side($viewer, $personId);
        $isAssigned = $place->word === QueuePlace::ASSIGNED;

        return [
            'barName' => $this->parts->nameInBar($basis, $personId),
            'serverNow' => $this->clock->now()->format('Y-m-d\TH:i:s.v\Z'),
            'bookingId' => $booking->id,
            'state' => $place->word,
            'ahead' => $place->ahead,
            'waitMinutes' => $place->waitMinutes,
            'waitUntil' => $place->word === QueuePlace::WAITING ? $place->entry?->max_wait_until->toIso8601ZuluString() : null,
            'doctor' => $isAssigned && $booking->doctor_id !== null ? $this->with->introduced($booking->doctor_id) : null,
            'callUrl' => $isAssigned ? $this->call->forPatient($booking->id, $personId) : null,
            'feeTaka' => $booking->fee_taka,
            'leave' => $this->parts->leaveOffer($viewer, $booking, $place->entry),
            'bookingUrl' => "/app/people/{$personId}/bookings/{$booking->id}",
            'emergencyUrl' => $this->parts->emergencyUrl($personId),
            'help' => $this->help->handle($this->access->homeArea($viewer, $personId)),
        ];
    }

    /** @return list<array{mode: string, feeTaka: int}> only what has a price now */
    private function modes(): array
    {
        $specialityId = GpSpeciality::id();
        $now = $this->clock->now();
        $modes = [];
        foreach ($specialityId === null ? [] : InstantDesk::MODES as $mode) {
            $quote = $this->fees->forSpeciality($specialityId, BookingKind::Instant->value, $mode, $now);
            if ($quote !== null) {
                $modes[] = ['mode' => $mode, 'feeTaka' => $quote->feeTaka];
            }
        }

        return $modes;
    }
}
