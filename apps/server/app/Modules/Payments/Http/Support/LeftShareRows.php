<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Models\User;
use App\Modules\Payments\Actions\Earnings\LeftShare;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\BasketDiscounts;
use App\Modules\Payments\Support\LeftShares;
use App\Modules\Payments\Support\OwnSide;
use Illuminate\Support\Facades\Gate;

/** The shares that nobody earned, for the page of refunds: whoever sees them asks, and a second person answers under "waiting". */
final readonly class LeftShareRows
{
    public function __construct(private LeftShares $left, private DoctorPayees $doctors, private OwnSide $ownSide) {}

    /** @return array{rows: list<array<string, mixed>>, hasMore: bool} the oldest first; rows of LeftShareRow */
    public function of(User $viewer): array
    {
        $found = $this->left->first(WaitingRows::AT_ONCE + 1);
        $earnings = collect($found)->take(WaitingRows::AT_ONCE);
        if ($earnings->isEmpty()) {
            return ['rows' => [], 'hasMore' => false];
        }
        $doctors = $this->doctors->of(array_values($earnings->pluck('doctor_id')->unique()->map(strval(...))->all()));
        $baskets = Checkout::query()->with('payments')->where('purpose_type', 'booking')->whereIn('purpose_id', $earnings->pluck('booking_id'))
            ->whereIn('status', CheckoutStatus::BOUGHT)->get()->keyBy('purpose_id');
        $asked = MoneyApproval::query()->where('kind', LeftShare::KIND)->whereIn('subject_id', $earnings->pluck('id'))->where('status', 'pending')->pluck('subject_id');
        $sides = $earnings->mapWithKeys(static fn (DoctorEarning $one): array => [$one->id => [
            [$doctors[$one->doctor_id]->userId, null],
            ...(($basket = $baskets->get($one->booking_id)) === null ? [] : [[$basket->payer_user_id, $basket->person_id]]),
        ]]);
        $own = $this->ownSide->of($viewer, array_merge(...array_values($sides->all())));
        $mayRead = Gate::forUser($viewer)->allows('payments.ledger.read');

        return ['rows' => array_values($earnings->map(static function (DoctorEarning $one) use ($doctors, $baskets, $asked, $sides, $own, $mayRead): array {
            $isOwn = array_any($sides[$one->id], static fn (array $side): bool => $own[OwnSide::key(...$side)]);
            $whyNot = $isOwn ? 'own_side' : ($asked->contains($one->id) ? 'waits' : null);
            $basket = $baskets->get($one->booking_id);
            $payment = $basket?->payments->firstWhere('status', 'paid');

            return ['id' => $one->id, 'doctorName' => $doctors[$one->doctor_id]->name, 'leftTaka' => $one->share_taka - $one->clawed_back_taka, 'hasDiscount' => $basket !== null && BasketDiscounts::of($basket)->total() > 0,
                'since' => $one->needs_decision_at?->toIso8601ZuluString(), 'paymentUrl' => $payment === null || ! $mayRead ? null : MoneyAddress::payment($payment->id),
                'askUrl' => $whyNot === null ? MoneyAddress::leftShare($one->id) : null, 'whyNot' => $whyNot];
        })->all()), 'hasMore' => count($found) > WaitingRows::AT_ONCE];
    }
}
