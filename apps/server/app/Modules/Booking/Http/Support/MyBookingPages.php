<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Http\ETag;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Actions\Booking\ListBookings;
use App\Modules\Booking\Contracts\AlertDoor;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Contracts\ReviewDoor;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\AlertCallsMissed;
use App\Modules\Doctors\Support\CannotCome;
use Carbon\CarbonImmutable;

/**
 * The props of `patient/booking/list` and `patient/booking/show` (types/booking-pages.d.ts). What only the patient's side may know
 * stands in `own`, and for a reader that key does not exist. The Actions have asked for the access before.
 */
final class MyBookingPages
{
    public function __construct(
        private readonly BookingParts $parts,
        private readonly IntakeParts $intake,
        private readonly MoveOffers $moves,
        private readonly DoctorOutPart $doctorOut,
        private readonly CannotCome $cannotCome,
        private readonly CallDoor $call,
        private readonly ReviewDoor $review,
        private readonly AlertDoor $alerts,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  ListBookings::UPCOMING|ListBookings::PAST  $tab
     * @param  Paginated<Booking>  $page
     * @return array<string, mixed> BookingListViewPage
     */
    public function list(PersonBasis $basis, string $personId, string $tab, Paginated $page): array
    {
        $side = $basis !== PersonBasis::Shared;
        $facts = $this->parts->factsOf($page->data);
        $out = self::outOf($page->data, $this->cannotCome);
        $notHeld = AlertCallsMissed::among($page->data);
        $checked = $side ? $this->parts->checkedUntilOf($page->data) : [];

        return [
            'tab' => $tab,
            'bookings' => $page->through(fn (Booking $booking): array => [
                'booking' => $facts[$booking->id],
                'doctorCannotCome' => isset($out[$booking->id]),
                'callNotHeld' => isset($notHeld[$booking->id]),
                'url' => self::listUrl($personId)."/{$booking->id}",
                ...($side ? ['own' => [
                    'payBy' => $booking->status === 'pending_payment' && ! isset($checked[$booking->id]) ? $booking->pay_by?->toIso8601ZuluString() : null,
                    'checkedUntil' => $checked[$booking->id] ?? null,
                ]] : []),
            ])->toArray(),
            'bookUrl' => $side ? "/app/people/{$personId}/book" : null,
            'barName' => $this->parts->nameInBar($basis, $personId),
        ];
    }

    /**
     * @param  mixed  $day  the ?day= of the page: which day of the free times is open
     * @return array<string, mixed> BookingShowPage
     */
    public function show(User $viewer, PersonBasis $basis, Booking $booking, mixed $day): array
    {
        $facts = $this->parts->facts($booking);
        $notHeld = $this->notHeld($viewer, $basis, $booking);

        return [
            'booking' => $facts,
            'doctorCannotCome' => $this->parts->doctorCannotCome($booking),
            'callNotHeld' => $notHeld,
            'earlier' => $this->parts->earlier($booking),
            'listUrl' => self::listUrl($booking->person_id),
            'barName' => $this->parts->nameInBar($basis, $booking->person_id),
            ...($basis === PersonBasis::Shared ? [] : ['own' => $this->own($viewer, $booking, $day, $this->isOver($booking, $facts['endsAt']), $notHeld !== null)]),
        ];
    }

    /**
     * The bookings whose doctor cannot come, asked once for a whole page. Only a paid one that has not begun can lose its doctor.
     *
     * @param  list<Booking>  $bookings
     * @return array<string, true> by booking id
     */
    public static function outOf(array $bookings, CannotCome $cannotCome): array
    {
        $slots = [];
        foreach ($bookings as $booking) {
            if ($booking->status === BookingStatus::Confirmed->value && $booking->slot_id !== null) {
                $slots[$booking->slot_id] = $booking->id;
            }
        }

        return array_fill_keys(array_values(array_intersect_key($slots, array_flip($cannotCome->among(array_keys($slots))))), true);
    }

    /** @return array<string, mixed> BookingOwnPart */
    private function own(User $viewer, Booking $booking, mixed $day, bool $isOver, bool $isNotHeld): array
    {
        $consent = $this->parts->consent($viewer, $booking);

        return [
            'version' => ETag::forModel($booking),
            'bookedBy' => $this->parts->bookedBy($viewer, $booking),
            'movedBy' => $this->parts->movedBy($viewer, $booking),
            'cancelledBy' => $isNotHeld ? null : $this->parts->cancelledBy($viewer, $booking),
            'checkedUntil' => $this->parts->checkedUntilOf([$booking])[$booking->id] ?? null,
            'refund' => $this->parts->refund($booking),
            'move' => $this->moves->of($booking, $day),
            'cancel' => $this->parts->cancelOffer($viewer, $booking),
            'waitUrl' => BookingParts::waitUrl($booking),
            'doctorActed' => $this->doctorOut->line($booking),
            'rules' => $this->parts->rules($booking),
            'readers' => $this->parts->readers($viewer, $booking),
            'intake' => $this->intake->form($viewer, $booking),
            'voice' => $this->intake->voice($viewer, $booking),
            'formClosed' => $this->parts->formClosed($viewer, $booking->person_id),
            'consent' => $isOver && $consent['state'] !== 'given' ? null : $consent,
            'bookAgainUrl' => $isOver ? self::again($booking) : null,
            'callUrl' => $this->call->forPatient($booking->id, $booking->person_id),
            'recordingUrl' => $this->call->recordingForPatient($viewer, $booking->id, $booking->person_id),
            'reviewUrl' => $this->review->forPatient($viewer, $booking->id),
        ];
    }

    /**
     * A call after a dangerous value that did not take place. That there was such a value reads only who may read it: who helps with the
     * bookings, or was shown them, gets one plain sentence, and nothing says that there is more.
     *
     * @return array{title: string, body: string|null, emergencyUrl: string|null}|null CallNotHeld
     */
    private function notHeld(User $viewer, PersonBasis $basis, Booking $booking): ?array
    {
        if (AlertCallsMissed::among([$booking]) === []) {
            return null;
        }

        return $basis !== PersonBasis::Shared && $booking->critical_alert_id !== null && $this->alerts->mayKnow($viewer, $booking->critical_alert_id)
            ? ['title' => Words::get('booking_mine.alert_call.title'), 'body' => Words::get('booking_mine.alert_call.body'), 'emergencyUrl' => $this->parts->emergencyUrl($booking->person_id)]
            : ['title' => Words::get('booking_mine.not_held.title'), 'body' => null, 'emergencyUrl' => null];
    }

    /** The same again: another consult of "a doctor now", or another time with this doctor. The doctor of an alert may have no times to book. */
    private static function again(Booking $booking): string
    {
        return match ($booking->kind) {
            BookingKind::Instant->value => BookingWay::instant($booking->person_id),
            BookingKind::AlertFollowup->value => BookingWay::start($booking->person_id),
            default => BookingWay::start($booking->person_id, $booking->doctor_id),
        };
    }

    /** Is there nothing to come any more: it ended, or its time is over? */
    private function isOver(Booking $booking, ?string $endsAt): bool
    {
        if (! in_array($booking->status, BookingStatus::AHEAD, true)) {
            return true;
        }

        return $booking->status !== BookingStatus::InCall->value && $endsAt !== null && $this->clock->now()->greaterThanOrEqualTo(CarbonImmutable::parse($endsAt));
    }

    private static function listUrl(string $personId): string
    {
        return "/app/people/{$personId}/bookings";
    }
}
