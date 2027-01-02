<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Http\Paginated;
use App\Modules\Accounts\Actions\Consent\GiveReferralConsent;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Actions\Referrals\ListReferrals;
use App\Modules\Booking\Enums\ReferralState;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\ReferralAccess;
use App\Modules\Booking\Support\ReferralStates;
use App\Modules\Booking\Support\ReferralTargets;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\SpecialityDoctors;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;

/**
 * The words and links of the pages about a referral. Every address the browser gets stands here; a button that would be refused has no
 * address (types/booking-pages.d.ts, "12c").
 *
 * @phpstan-type ReferralLine array{kind: string, from: string|null, toDoctor: string|null, toSpeciality: string|null, askedAt: string, until: string, state: string}
 */
final class ReferralPages
{
    public function __construct(
        private readonly ReferralStates $states,
        private readonly ReferralTargets $targets,
        private readonly BookedWith $with,
        private readonly GiveReferralConsent $consent,
        private readonly ListReferrals $list,
        private readonly BookingAccess $bookings,
        private readonly BookingParts $parts,
        private readonly ReferralAccess $access,
    ) {}

    public static function listUrl(string $personId): string
    {
        return "/app/people/{$personId}/referrals";
    }

    public static function url(string $personId, string $referralId): string
    {
        return self::listUrl($personId)."/{$referralId}";
    }

    /** Where the page of the times sends the time that was picked. */
    public static function bookUrl(string $personId, Referral $referral): string
    {
        return self::url($personId, $referral->id).'/bookings';
    }

    /**
     * @param  Paginated<Referral>  $page
     * @return array<string, mixed> ReferralListPage
     */
    public function list(PersonBasis $basis, string $personId, Paginated $page): array
    {
        $lines = $this->lines($page->data);

        return [
            'barName' => $this->parts->nameInBar($basis, $personId),
            'referrals' => $page->through(fn (Referral $one): array => ['referral' => $lines[$one->id], 'url' => self::url($personId, $one->id)])->toArray(),
            'bookingsUrl' => "/app/people/{$personId}/bookings",
        ];
    }

    /** @return array<string, mixed> ReferralPage */
    public function show(PersonBasis $basis, string $personId, Referral $referral): array
    {
        $state = $this->states->of($referral);
        $isOpen = $state === ReferralState::Waiting || $state === ReferralState::Agreed;
        $toGone = $isOpen && ! $this->targets->isThere($referral);
        $text = $state === ReferralState::Waiting ? $this->consent->text(App::getLocale()) : null;
        $here = self::url($personId, $referral->id);

        return [
            'barName' => $this->parts->nameInBar($basis, $personId),
            'referral' => $this->lines([$referral])[$referral->id],
            'reason' => $referral->reason_enc,
            'text' => $text === null ? null : ['version' => $text->version, 'locale' => $text->locale, 'title' => $text->title, 'body' => $text->body],
            'acceptUrl' => $text === null ? null : "{$here}/accept",
            'declineUrl' => $isOpen ? "{$here}/decline" : null,
            'bookUrl' => $state !== ReferralState::Agreed || $toGone ? null
                : ($referral->to_doctor_id === null ? BookingWay::doctors($personId, $referral->id) : BookingWay::start($personId, $referral->to_doctor_id)),
            'toGone' => $toGone,
            'bookingUrl' => $state === ReferralState::Booked ? "/app/people/{$personId}/bookings/{$referral->booking_id}" : null,
            'listUrl' => self::listUrl($personId),
        ];
    }

    /** @return array{waiting: int, url: string}|null ReferralCount, for the list of consults */
    public function count(PersonBasis $basis, string $personId): ?array
    {
        $waiting = $this->list->waiting($basis, $personId);

        return $waiting === null ? null : ['waiting' => $waiting, 'url' => self::listUrl($personId)];
    }

    /** @return array{kind: string, from: string|null, speciality: string}|null FieldReferral, for the list of the doctors: an agreed referral to any doctor of a field */
    public function field(string $personId, mixed $referralId): ?array
    {
        $referral = is_string($referralId) && Str::isUuid($referralId) ? $this->access->of($personId)->whereNull('to_doctor_id')->find(strtolower($referralId)) : null;
        $slug = $referral === null || $this->states->of($referral) !== ReferralState::Agreed || ! $this->targets->isThere($referral) ? null
            : SpecialityDoctors::slug((string) $referral->to_speciality_id);

        return $referral === null || $slug === null ? null : ['kind' => $referral->kind, 'from' => $this->doctor($referral->from_doctor_id), 'speciality' => $slug];
    }

    /** @return array{kind: string, from: string|null}|null ReferralNote, for the page of the times */
    public function note(?Referral $referral): ?array
    {
        return $referral === null ? null : ['kind' => $referral->kind, 'from' => $this->doctor($referral->from_doctor_id)];
    }

    /**
     * Why this patient comes, for the doctor of the booking (FL-42 step 3): only of the booking the patient made after their yes, only to a
     * doctor the yes was for, and only while that doctor serves the booking.
     *
     * @return array{kind: string, from: string|null, reason: string, askedAt: string}|null ReferralReason
     */
    public function reason(Booking $booking, string $doctorId): ?array
    {
        $referral = Referral::query()->where('booking_id', $booking->id)->where('status', ReferralStatus::Booked->value)->first();
        if ($referral === null || ! $this->targets->fits($referral, $doctorId) || ! $this->bookings->doctorMayRead($doctorId, $booking)) {
            return null;
        }

        return ['kind' => $referral->kind, 'from' => $this->doctor($referral->from_doctor_id), 'reason' => $referral->reason_enc, 'askedAt' => $referral->created_at->toIso8601ZuluString()];
    }

    /**
     * @param  list<Referral>  $referrals
     * @return array<string, ReferralLine> by referral id
     */
    private function lines(array $referrals): array
    {
        $states = $this->states->ofMany($referrals);
        $doctors = $this->with->doctors(array_values(array_unique(array_filter([...array_column($referrals, 'from_doctor_id'), ...array_column($referrals, 'to_doctor_id')]))));
        $fields = $this->with->specialities(array_values(array_unique(array_filter(array_column($referrals, 'to_speciality_id')))), App::getLocale());
        $lines = [];
        foreach ($referrals as $one) {
            $lines[$one->id] = [
                'kind' => $one->kind,
                'from' => self::named($doctors[$one->from_doctor_id] ?? null),
                'toDoctor' => $one->to_doctor_id === null ? null : self::named($doctors[$one->to_doctor_id] ?? null),
                'toSpeciality' => $one->to_speciality_id === null ? null : ($fields[$one->to_speciality_id] ?? null),
                'askedAt' => $one->created_at->toIso8601ZuluString(),
                'until' => $one->expires_at->toIso8601ZuluString(),
                'state' => $states[$one->id]->value,
            ];
        }

        return $lines;
    }

    private function doctor(string $doctorId): ?string
    {
        return self::named($this->with->doctors([$doctorId])[$doctorId] ?? null);
    }

    /** @param  array{name: string|null, title: string|null}|null  $doctor */
    private static function named(?array $doctor): ?string
    {
        return $doctor === null || $doctor['name'] === null ? null : trim("{$doctor['title']} {$doctor['name']}");
    }
}
