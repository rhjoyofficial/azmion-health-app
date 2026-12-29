<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The props of `patient/booking/steps`. BookingController::show() of group B renders the page for the patient's side while the
 * booking waits for its payment.
 */
final class StepsPage
{
    public function __construct(
        private readonly BookingParts $parts,
        private readonly IntakeParts $intake,
        private readonly BookingAccess $access,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array<string, mixed> BookingStepsPage of types/booking-pages.d.ts
     *
     * @throws NotFoundHttpException this login does not act for the person
     */
    public function props(User $viewer, Booking $booking): array
    {
        $personId = $booking->person_id;
        $basis = $this->access->side($viewer, $personId);

        return [
            'barName' => $this->parts->nameInBar($basis, $personId),
            'booking' => $this->parts->facts($booking),
            'payBy' => $booking->pay_by?->toIso8601ZuluString(),
            'checkedUntil' => $this->parts->checkedUntilOf([$booking])[$booking->id] ?? null,
            // To the millisecond: the page counts the seconds from here.
            'serverNow' => $this->clock->now()->format('Y-m-d\TH:i:s.v\Z'),
            'readers' => $this->parts->readers($viewer, $booking),
            'intake' => $this->intake->form($viewer, $booking),
            'voice' => $this->intake->voice($viewer, $booking),
            'formClosed' => $this->parts->formClosed($viewer, $personId),
            'rules' => $this->parts->rules($booking),
            'consent' => $this->parts->consent($viewer, $booking),
            'pay' => $this->parts->pay($viewer, $booking),
            'cancel' => $this->parts->cancelOffer($viewer, $booking),
            'timesUrl' => $booking->doctor_id === null ? BookingWay::instant($personId) : BookingWay::times($personId, $booking->doctor_id),
            'emergencyUrl' => $this->parts->emergencyUrl($personId),
        ];
    }
}
