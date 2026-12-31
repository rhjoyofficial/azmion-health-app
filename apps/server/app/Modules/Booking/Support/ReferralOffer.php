<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Booking\Enums\ReferralState;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Referral;
use App\Modules\Calls\Contracts\ServesConsult;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Doctors\Support\ApprovedDoctor;

/**
 * May this doctor send the patient of this consult on, and for what (DC-28, plan-WP-19 decision 28)? For the page only, so that it shows
 * no form that ProposeReferral would refuse. ProposeReferral asks everything again under its lock.
 */
final readonly class ReferralOffer
{
    /** The call is over; the papers may still be open. */
    public const array OVER = ['ended', 'closed'];

    private const array KINDS = ['referral', 'second_opinion'];

    public function __construct(
        private ServesConsult $serves,
        private ConsultFacts $consults,
        private BookablePerson $bookable,
        private DoctorOfOwnSide $ownSide,
        private ReferralStates $states,
        private SettingsService $settings,
    ) {}

    /** @return array{url: string, kinds: list<string>, validDays: int, reasonMin: int, reasonMax: int}|null WorkReferral; null: nothing is offered */
    public function of(User $doctor, string $consultId): ?array
    {
        $consult = $this->consults->byId($consultId);
        if ($consult === null || ! in_array($consult['status'], self::OVER, true)
            || ! $doctor->can(BookingPermissions::REFERRAL_CREATE) || ! $this->serves->serves($doctor, $consultId)) {
            return null;
        }
        $doctorId = ApprovedDoctor::idOf($doctor);
        if ($doctorId === null || ! $this->bookable->is($consult['personId']) || $this->ownSide->is($doctorId, $consult['personId'])) {
            return null;
        }

        return [
            'url' => "/console/consults/{$consultId}/referral", 'kinds' => array_values(array_diff(self::KINDS, $this->open($consultId))),
            'validDays' => $this->settings->int('referral.valid_days'), 'reasonMin' => ReferralWish::REASON_MIN, 'reasonMax' => ReferralWish::REASON_MAX,
        ];
    }

    /** @return list<string> the kinds that still wait for the patient or for the consult; one of a kind at a time */
    private function open(string $consultId): array
    {
        $open = array_values(Referral::query()->where('from_consult_id', $consultId)->whereRaw(ReferralStatus::OPEN_SQL)->get()->all());
        $states = $this->states->ofMany($open);

        return array_values(array_map(fn (Referral $one): string => $one->kind,
            array_filter($open, fn (Referral $one): bool => $states[$one->id] !== ReferralState::Expired)));
    }
}
