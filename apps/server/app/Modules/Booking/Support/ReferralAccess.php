<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\Referral;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who reads and answers a referral on the patient's side (plan-WP-12 decision 43): the person and a manager of the family, because it says
 * why another doctor should look. A caregiver and whoever the bookings were shared with get the 404 of an unknown id. A referral belongs
 * to the person of the consult it comes from; it has no person of its own.
 */
final class ReferralAccess
{
    public function __construct(private readonly PersonGuard $guard, private readonly ConsultFacts $consults) {}

    /** The basis, or 404. */
    public function side(User $viewer, string $personId): PersonBasis
    {
        $basis = $this->guard->authorize($viewer, $personId, Scope::Manage);

        return self::mayAnswer($basis) ? $basis : throw new NotFoundHttpException;
    }

    public static function mayAnswer(PersonBasis $basis): bool
    {
        return in_array($basis, [PersonBasis::Own, PersonBasis::FamilyManager], true);
    }

    /** @return Builder<Referral> every referral of this person; whoever calls has asked side() */
    public function of(string $personId): Builder
    {
        return Referral::query()->whereIn('from_consult_id', $this->consults->idsOf($personId));
    }

    public function find(string $personId, string $referralId): Referral
    {
        return (Str::isUuid($referralId) ? $this->of($personId)->whereKey($referralId)->first() : null) ?? throw new NotFoundHttpException;
    }

    /** For a write, inside its transaction: the person first, as everywhere (README, lock table), then the referral. */
    public function lock(User $viewer, string $personId, string $referralId): Referral
    {
        $this->side($viewer, $personId);
        $this->guard->hold($personId);
        $this->side($viewer, $personId);

        return (Str::isUuid($referralId) ? $this->of($personId)->whereKey($referralId)->lockForUpdate()->first() : null) ?? throw new NotFoundHttpException;
    }

    /** The app names the referral alone: its person, or the 404 of an unknown id. The Action asks for the access. */
    public function personOf(string $referralId): string
    {
        $consultId = Str::isUuid($referralId) ? Referral::query()->whereKey($referralId)->value('from_consult_id') : null;

        return $this->consults->byId(is_string($consultId) ? $consultId : '')['personId'] ?? throw new NotFoundHttpException;
    }
}
