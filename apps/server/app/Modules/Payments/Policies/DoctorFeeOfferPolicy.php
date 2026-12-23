<?php

declare(strict_types=1);

namespace App\Modules\Payments\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Support\OfferRows;
use App\Modules\Payments\Support\OfferSide;
use Illuminate\Auth\Access\Response;

/**
 * The console side of the talk about a doctor's fee (plan-WP-11 decision 30 and the route table), for an applicant (who has
 * no role) and for a doctor: the row of the login itself, never another one. The admin side stands on the key
 * `payments.settings.change`. Whether an offer is still open is the answer of the Action (409), not of this Policy.
 */
final class DoctorFeeOfferPolicy extends BasePolicy
{
    public function viewOwn(User $user): Response
    {
        return DoctorRows::ownIds($user)->exists() ? Response::allow() : $this->notFound();
    }

    public function propose(User $user): Response
    {
        return DoctorRows::ownIds($user)->whereIn('status', OfferRows::MAY_OFFER)->exists() ? Response::allow() : $this->notFound();
    }

    public function answer(User $user, DoctorFeeOffer $offer): Response
    {
        return $this->own($user, $offer, OfferSide::Admin);
    }

    public function withdraw(User $user, DoctorFeeOffer $offer): Response
    {
        return $this->own($user, $offer, OfferSide::Doctor);
    }

    private function own(User $user, DoctorFeeOffer $offer, OfferSide $madeBy): Response
    {
        return $offer->made_by_side === $madeBy->value && DoctorRows::ownIds($user)->where('id', $offer->doctor_id)->exists()
            ? Response::allow() : $this->notFound();
    }
}
