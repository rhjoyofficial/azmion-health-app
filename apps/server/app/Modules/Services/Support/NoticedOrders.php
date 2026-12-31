<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Services\Models\ServiceOrder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Which orders a notice may still lead this login to, and whether an SMS about one may still leave: what the page of the order would say now. */
final class NoticedOrders implements MayStillHear
{
    public function __construct(private readonly PersonGuard $guard, private readonly PartnerSide $partners) {}

    /**
     * Those of the patient's side, as OrderAccess::open() decides.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function ofSide(User $reader, array $ids): array
    {
        $open = [];
        foreach ($ids === [] ? [] : ServiceOrder::query()->whereKey($ids)->get(['id', 'person_id', 'kind']) as $order) {
            if ($this->holds($reader, $order->person_id, Scope::Bookings) && ($order->kind !== OrderAccess::MEDICINE || $this->holds($reader, $order->person_id, Scope::Prescriptions))) {
                $open[] = $order->id;
            }
        }

        return $open;
    }

    /**
     * Those of the partner this login works for now.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function ofPartner(User $reader, array $ids): array
    {
        try {
            return $ids === [] ? [] : array_values($this->partners->orders($reader)->whereKey($ids)->pluck('id')->map(strval(...))->all());
        } catch (NotFoundHttpException) {
            return [];
        }
    }

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        if ($about === null) {
            return false;
        }
        $user = User::query()->find($userId);

        return $user !== null
            && ($about->type === OrderNotices::PARTNER_ORDER ? $this->ofPartner($user, [$about->id]) : $this->ofSide($user, [$about->id])) !== [];
    }

    private function holds(User $reader, string $personId, Scope $scope): bool
    {
        return ! in_array($this->guard->basisOf($reader, $personId, $scope), [null, PersonBasis::Shared], true);
    }
}
