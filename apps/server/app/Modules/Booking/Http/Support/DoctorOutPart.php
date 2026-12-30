<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Booking\Support\DoctorOutOrder;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Contracts\PassMoney;
use Illuminate\Support\Facades\App;

/**
 * What the doctor's side did with a booking, for the patient's side (PA-37, WB-32; plan-WP-19 decisions 16 to 19). The sentence is fixed:
 * the doctor could not come. The reason is nowhere in it. The caller has asked BookingAccess::side().
 */
final class DoctorOutPart
{
    public function __construct(
        private readonly Interventions $interventions,
        private readonly PassDeals $deals,
        private readonly PassMoney $money,
        private readonly BookedWith $with,
        private readonly BookingParts $parts,
        private readonly GiveConsultConsent $consent,
        private readonly ConsentHolds $holds,
        private readonly Clock $clock,
    ) {}

    /**
     * The line on the page of the booking that leads to newDoctor(), or says what happened.
     *
     * @return array{kind: 'offer'|'new_doctor'|'new_time'|'cancelled', url: string|null}|null DoctorActed; null: nothing the patient has not answered
     */
    public function line(Booking $booking): ?array
    {
        $last = $this->interventions->lastOf($booking->id);
        $kind = $last === null ? null : $this->kind($booking, $last);

        return $kind === null ? null : ['kind' => $kind, 'url' => $kind === 'cancelled' ? null : self::address($booking, 'new-doctor')];
    }

    /**
     * The page: a dearer doctor who is offered, another doctor at once, or another time. Null: there is nothing (left) to tell, the page of
     * the booking says how it stands.
     *
     * @return array<string, mixed>|null NewDoctorPage without the name in the bar
     */
    public function page(User $viewer, Booking $booking): ?array
    {
        $last = $this->interventions->lastOf($booking->id);
        $kind = $last === null ? null : $this->kind($booking, $last);
        if ($last === null || $kind === null || $kind === 'cancelled') {
            return null;
        }
        $first = $this->with->doctors([$last->doctorId])[$last->doctorId] ?? null;

        return [
            'kind' => $kind,
            'version' => ETag::forModel($booking),
            'booking' => $this->parts->facts($booking),
            'firstDoctor' => $first,
            'oldStart' => $last->oldStart->toIso8601ZuluString(),
            'newDoctor' => $last->newDoctorId === null ? null : $this->with->doctors([$last->newDoctorId])[$last->newDoctorId] ?? null,
            'oldTaka' => $last->oldFeeTaka,
            'newTaka' => $last->newFeeTaka,
            'offer' => $kind === 'offer' ? $this->offer($viewer, $booking, $last) : null,
            'consent' => $kind === 'new_time' ? null : $this->consentFor($viewer, $booking, $last),
            'agreeUrl' => $kind === 'new_time' ? self::address($booking, 'new-time/ok') : null,
            'cancel' => $this->parts->cancelOffer($viewer, $booking),
            'bookingUrl' => "/app/people/{$booking->person_id}/bookings/{$booking->id}",
        ];
    }

    /** @return 'offer'|'new_doctor'|'new_time'|'cancelled'|null */
    private function kind(Booking $booking, Intervention $last): ?string
    {
        if ($last->action === DoctorOutOrder::CANCEL) {
            return $booking->status === BookingStatus::Cancelled->value ? 'cancelled' : null;
        }
        if ($booking->status !== BookingStatus::Confirmed->value || $booking->scheduled_start === null || $this->clock->now()->greaterThanOrEqualTo($booking->scheduled_start)) {
            return null;
        }
        if ($last->isPending()) {
            // Over, and the job of this minute has not run: "choose another time" follows in a moment.
            return $this->deals->find($last->id)?->isOffered === true ? 'offer' : null;
        }
        // The patient has chosen something else since, or has answered.
        if ($last->newStart === null || ! $booking->scheduled_start->equalTo($last->newStart)) {
            return null;
        }
        if ($last->action === DoctorOutOrder::PASS) {
            return $last->newDoctorId === $booking->doctor_id && $last->decision === Intervention::NOT_NEEDED && ! $this->holds->for($booking) ? 'new_doctor' : null;
        }

        return $booking->moves()->orderByDesc('moved_at')->orderByDesc('id')->first()?->agreed_at === null ? 'new_time' : null;
    }

    /** @return array<string, mixed> PassOffer: what it costs more and how it can be paid; without the sums for whoever may not pay */
    private function offer(User $viewer, Booking $booking, Intervention $offer): array
    {
        $mayPay = $this->deals->mayDecide($viewer, $offer->id);
        $sums = $mayPay ? $this->money->offer($offer->id, $viewer) : null;
        $checkedUntil = $sums['checked_until'] ?? null;

        return [
            'id' => $offer->id,
            'until' => ($offer->decisionDueAt ?? $offer->oldStart)->toIso8601ZuluString(),
            'serverNow' => $this->clock->now()->toIso8601ZuluString(),
            'differenceTaka' => (int) $offer->differenceTaka,
            'walletTaka' => $sums['wallet_taka'] ?? 0,
            'leftTaka' => $sums['due_taka'] ?? 0,
            'dueAllowed' => $sums['due_allowed'] ?? false,
            'checkedUntil' => $checkedUntil?->toIso8601ZuluString(),
            // Payments says no to this consult whatever the patient answers, or a payment for it is looked at: then only "no" is left.
            'acceptUrl' => $sums !== null && $sums['why_not'] === null && $checkedUntil === null ? self::address($booking, 'new-doctor/accept') : null,
            'declineUrl' => self::address($booking, 'new-doctor/decline'),
        ];
    }

    /** @return array{version: int, locale: string, title: string, body: string, giveUrl: string|null}|null the yes to the new doctor; null: this viewer cannot say it, or it is said */
    private function consentFor(User $viewer, Booking $booking, Intervention $last): ?array
    {
        if ($this->consent->methodFor($viewer, $booking->person_id) === null || (! $last->isPending() && $this->holds->for($booking))) {
            return null;
        }
        $text = $this->consent->text(App::getLocale());

        return $text === null ? null : [
            'version' => $text->version, 'locale' => $text->locale, 'title' => $text->title, 'body' => $text->body,
            // Beside an offer it goes with the yes; after a pass that is done it is said alone.
            'giveUrl' => $last->isPending() ? null : self::address($booking, 'consent'),
        ];
    }

    private static function address(Booking $booking, string $step): string
    {
        return "/app/people/{$booking->person_id}/bookings/{$booking->id}/{$step}";
    }
}
