<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Referrals;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveReferralConsent;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Booking\Enums\ReferralState;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\ReferralAccess;
use App\Modules\Booking\Support\ReferralStates;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The patient's side answers a referral (plan-WP-12 decision 43). A yes is a row of evidence of the text `referral_share` and lets them
 * book; a no closes it, also after a yes as long as no booking stands, and then the consent is withdrawn. The person is held first, so two
 * clicks and the end of its days come one after the other.
 */
final class AnswerReferral
{
    public function __construct(
        private readonly ReferralAccess $access,
        private readonly ReferralStates $states,
        private readonly BookablePerson $bookable,
        private readonly GiveReferralConsent $consent,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $shownLocale  the language of the text the page showed
     *
     * @throws BookingProblem referral_closed (409)
     * @throws AccountsProblem consent_text_changed (409)
     * @throws NotFoundHttpException this login does not manage the person, or the referral is not theirs
     */
    public function yes(User $giver, string $personId, string $referralId, int $version, string $shownLocale): Referral
    {
        return DB::transaction(function () use ($giver, $personId, $referralId, $version, $shownLocale): Referral {
            $referral = $this->access->lock($giver, $personId, $referralId);
            $state = $this->states->of($referral);
            // The second click of two.
            if ($state === ReferralState::Agreed || $state === ReferralState::Booked) {
                return $referral;
            }
            if ($state !== ReferralState::Waiting) {
                throw new BookingProblem('referral_closed');
            }
            if (! $this->bookable->is($personId)) {
                throw new NotFoundHttpException;
            }
            $recordId = $this->consent->give($giver, $personId, $referral->id, $version, $shownLocale);

            return $this->write($referral, 'referral.agreed', ['status' => ReferralStatus::PatientConsented->value, 'consent_record_id' => $recordId]);
        }, 3);
    }

    /**
     * @throws BookingProblem referral_booked, referral_closed (409)
     * @throws NotFoundHttpException
     */
    public function no(User $giver, string $personId, string $referralId): Referral
    {
        return DB::transaction(function () use ($giver, $personId, $referralId): Referral {
            $referral = $this->access->lock($giver, $personId, $referralId);
            $state = $this->states->of($referral);
            if ($state === ReferralState::Declined) {
                return $referral;
            }
            if ($state === ReferralState::Booked) {
                throw new BookingProblem('referral_booked');
            }
            if ($state === ReferralState::Expired) {
                throw new BookingProblem('referral_closed');
            }
            if ($state === ReferralState::Agreed) {
                $this->consent->withdraw($giver, $personId, $referral->id, (string) $referral->consent_record_id);
            }

            return $this->write($referral, 'referral.declined', ['status' => ReferralStatus::Declined->value]);
        }, 3);
    }

    /** @param  array{status: string, consent_record_id?: string}  $values */
    private function write(Referral $referral, string $event, array $values): Referral
    {
        $before = $referral->status;
        $referral->forceFill([...$values, 'decided_at' => $this->clock->now()])->save();
        $this->audit->audit($event, $referral, ['status' => $before], $values);

        return $referral;
    }
}
