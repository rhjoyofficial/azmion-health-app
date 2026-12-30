<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Referrals;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\BesideTheChange;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Enums\ReferralState;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DoctorOfOwnSide;
use App\Modules\Booking\Support\ReferralStates;
use App\Modules\Booking\Support\ReferralTargets;
use App\Modules\Booking\Support\ReferralWish;
use App\Modules\Calls\Contracts\ServesConsult;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\SpecialityDoctors;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The doctor of a consult that is over asks the patient to see another doctor (plan-WP-12 decision 43, FL-42 step 1). Nothing of the
 * patient goes to that doctor by it: that needs the patient's yes (AnswerReferral) and a booking. Only the doctor who serves the consult
 * now asks (Calls\Contracts\ServesConsult), and neither of the two doctors is on the patient's own side.
 */
final class ProposeReferral
{
    public const string NOTICE = 'referral.waits';

    /** The call is over; the papers may still be open. */
    private const array OVER = ['ended', 'closed'];

    public function __construct(
        private readonly ServesConsult $serves,
        private readonly ConsultFacts $consults,
        private readonly PersonGuard $guard,
        private readonly BookablePerson $bookable,
        private readonly DoctorOfOwnSide $ownSide,
        private readonly ReferralTargets $targets,
        private readonly ReferralStates $states,
        private readonly ExpireReferrals $expire,
        private readonly PersonSide $side,
        private readonly Notifier $notifier,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws BookingProblem referral_too_early, referral_own_side, own_doctor, referral_open_already (409);
     *                        referral_to_self, referral_doctor_unknown, referral_speciality_unknown (422)
     * @throws NotFoundHttpException this login does not serve the consult now
     */
    public function handle(User $doctor, ReferralWish $wish): Referral
    {
        $personId = $this->consults->byId($wish->consultId)['personId'] ?? throw new NotFoundHttpException;

        return DB::transaction(function () use ($doctor, $wish, $personId): Referral {
            $this->guard->hold($personId);
            // Under the lock: a pass, a cancel or the end of the days may have come first.
            $doctorId = $this->serves->serves($doctor, $wish->consultId) ? ApprovedDoctor::idOf($doctor) : null;
            $consult = $this->consults->byId($wish->consultId);
            if ($doctorId === null || $consult === null || ! $this->bookable->is($personId)) {
                throw new NotFoundHttpException;
            }
            if (! in_array($consult['status'], self::OVER, true)) {
                throw new BookingProblem('referral_too_early');
            }
            if ($this->ownSide->is($doctorId, $personId)) {
                throw new BookingProblem('referral_own_side');
            }
            $this->assertTarget($doctor, $doctorId, $personId, $wish);
            $this->assertNoneIsOpen($wish);

            $referral = Referral::query()->create([
                'from_consult_id' => $wish->consultId, 'from_doctor_id' => $doctorId, 'kind' => $wish->kind,
                'to_doctor_id' => $wish->toDoctorId, 'to_speciality_id' => $wish->toSpecialityId,
                'reason_enc' => $wish->reason, 'status' => ReferralStatus::Proposed->value,
                'created_at' => $this->clock->now(), 'expires_at' => $this->clock->now()->addDays($this->settings->int('referral.valid_days')),
            ]);
            // Never the reason: it is about the patient's health.
            $this->audit->audit('referral.proposed', $referral, after: [
                'from_consult_id' => $referral->from_consult_id, 'kind' => $referral->kind, 'to_doctor_id' => $referral->to_doctor_id,
                'to_speciality_id' => $referral->to_speciality_id, 'expires_at' => $referral->expires_at,
            ]);
            $this->tell($referral, $personId);

            return $referral;
        }, 3);
    }

    private function assertTarget(User $doctor, string $doctorId, string $personId, ReferralWish $wish): void
    {
        if ($wish->toDoctorId === null) {
            if (! SpecialityDoctors::isOffered((string) $wish->toSpecialityId)) {
                throw new BookingProblem('referral_speciality_unknown', 422, 'to_speciality_id');
            }

            return;
        }
        if ($wish->toDoctorId === $doctorId) {
            throw new BookingProblem('referral_to_self', 422, 'to_doctor_id');
        }
        if (! $this->targets->isListed($wish->toDoctorId)) {
            throw new BookingProblem('referral_doctor_unknown', 422, 'to_doctor_id');
        }
        // One neutral sentence: who is close to the patient is not for this doctor to know.
        $this->ownSide->assertNot($wish->toDoctorId, $personId, $doctor, 'to_doctor_id');
    }

    private function assertNoneIsOpen(ReferralWish $wish): void
    {
        $open = Referral::query()->where('from_consult_id', $wish->consultId)->where('kind', $wish->kind)->whereRaw(ReferralStatus::OPEN_SQL)->lockForUpdate()->first();
        if ($open === null) {
            return;
        }
        // Its days are over and no look has closed it yet.
        if ($this->states->of($open) !== ReferralState::Expired) {
            throw new BookingProblem('referral_open_already');
        }
        $this->expire->end($open);
    }

    /** To whoever may answer: the person and the managers of the family. In the app only, and without a name. */
    private function tell(Referral $referral, string $personId): void
    {
        foreach (User::query()->whereIn('id', $this->side->userIds($personId, Scope::Manage))->orderBy('id')->get() as $user) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($user, self::NOTICE, [], new NotificationLink('referral', $referral->id), $personId,
                channels: [NotifyChannel::InApp], once: self::NOTICE.":{$referral->id}:{$user->id}"));
        }
    }
}
