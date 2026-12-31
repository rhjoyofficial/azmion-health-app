<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Models\User;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\OwnSide;
use App\Modules\Payments\Support\RefundQueue;
use App\Modules\Payments\Support\StaffNames;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/** The rows of the finance pages (types/payment-pages.d.ts), each list with a fixed number of questions. */
final class FinanceRows
{
    public function __construct(private readonly OwnSide $ownSide, private readonly RefundQueue $queue) {}

    /** @return array<string, mixed> FinancePaymentRow */
    public static function payment(Payment $payment): array
    {
        return ['id' => $payment->id, 'status' => $payment->status, 'amountTaka' => $payment->amount_taka, 'gateway' => $payment->gateway, 'tranId' => $payment->tran_id,
            'holdReason' => $payment->hold_reason, 'unusedReason' => $payment->unused_reason, 'at' => ($payment->paid_at ?? $payment->created_at)->toIso8601ZuluString(),
            'url' => MoneyAddress::payment($payment->id)];
    }

    /**
     * @param  iterable<Refund>  $refunds
     * @return list<array<string, mixed>> of FinanceRefundRow
     */
    public function refunds(User $viewer, iterable $refunds): array
    {
        $refunds = new Collection($refunds);
        $refunds->loadMissing('checkout');
        $ids = $refunds->where('status', RefundStatus::Initiated->value)->modelKeys();
        $unclear = MoneyDifference::query()->whereIn('refund_id', $ids)->where('kind', DifferenceKind::RefundUnknown->value)->where('status', 'open')->pluck('refund_id');
        $asked = MoneyApproval::query()->where('kind', TellPanel::KIND)->whereIn('subject_id', $unclear->merge($refunds->filter(RefundQueue::isHeldUp(...))->modelKeys()))->where('status', 'pending')->pluck('subject_id');
        $names = StaffNames::of($refunds->pluck('requested_by'));
        $own = $this->own($viewer, $refunds->pluck('checkout'));
        $gate = Gate::forUser($viewer);
        [$mayGive, $mayRead] = [$gate->allows(MoneyRights::HAND_REFUND), $gate->allows('payments.ledger.read')];

        return array_values($refunds->map(function (Refund $refund) use ($unclear, $asked, $names, $own, $mayGive, $mayRead): array {
            $isParked = RefundQueue::isParked($refund);
            $isHeldUp = RefundQueue::isHeldUp($refund);
            $isUnclear = $unclear->contains($refund->id) || $this->queue->mayBeLetGo($refund);
            // Held up: finance looks for the numbers it waits for, its own one does not exist yet.
            $bankNumber = $isHeldUp ? implode(', ', $refund->rule_snapshot[RefundQueue::WAITS_FOR] ?? []) : $refund->gateway_refund_no;
            $basket = $refund->checkout;
            $may = $mayGive && $basket !== null && ! $own[OwnSide::key($basket->payer_user_id, $basket->person_id)];

            return ['id' => $refund->id, 'status' => $refund->status, 'reason' => $refund->reason_code, 'amountTaka' => $refund->amount_taka, 'walletTaka' => $refund->wallet_taka,
                'toSendTaka' => $refund->to_send_taka, 'bankNumber' => $bankNumber, 'askedBy' => $names[$refund->requested_by] ?? null,
                'createdAt' => $refund->created_at->toIso8601ZuluString(), 'stuck' => $isHeldUp || $isUnclear ? 'unclear' : ($isParked ? 'tries_over' : null),
                'paymentUrl' => $refund->payment_id === null || ! $mayRead ? null : MoneyAddress::payment($refund->payment_id),
                'againUrl' => $may && $isParked ? MoneyAddress::refund($refund->id, 'again') : null,
                'toWalletUrl' => $may && $isParked ? MoneyAddress::refund($refund->id, 'to-wallet') : null,
                'panelUrl' => $may && $isUnclear && ! $asked->contains($refund->id) ? MoneyAddress::refund($refund->id, 'panel') : null];
        })->all());
    }

    /**
     * Without the reason: it is free text of a patient and is shown for one opened request only.
     *
     * @param  iterable<RefundRequest>  $requests
     * @return list<array<string, mixed>> of RefundRequestRow
     */
    public static function requests(iterable $requests): array
    {
        $requests = new Collection($requests);
        $requests->loadMissing('checkout');

        return array_values($requests->map(static fn (RefundRequest $one): array => [...self::requestFacts($one), 'openUrl' => MoneyAddress::openRequest($one->id)])->all());
    }

    /** @return array<string, mixed>|null RefundRequestOpen; null: there is none */
    public function openRequest(User $viewer, ?RefundRequest $request): ?array
    {
        $basket = $request?->checkout;
        if ($request === null || $basket === null || $request->status !== 'open') {
            return null;
        }
        $payment = $basket->payments()->whereNotNull('paid_at')->where('late_after_hold', false)->first();

        return [...self::requestFacts($request), 'reason' => $request->reason,
            'paymentUrl' => $payment === null || ! Gate::forUser($viewer)->allows('payments.ledger.read') ? null : MoneyAddress::payment($payment->id),
            'answerUrl' => $this->own($viewer, [$basket])[OwnSide::key($basket->payer_user_id, $basket->person_id)] ? null : MoneyAddress::answerRequest($request->id)];
    }

    /** @return array{id: string, askedAt: string, paidTaka: int, byOffice: bool} */
    private static function requestFacts(RefundRequest $one): array
    {
        return ['id' => $one->id, 'askedAt' => $one->created_at->toIso8601ZuluString(), 'paidTaka' => $one->checkout->money_paid_taka ?? 0, 'byOffice' => $one->asked_by !== $one->for_user_id];
    }

    /**
     * @param  iterable<Checkout|null>  $baskets
     * @return array<string, bool>
     */
    private function own(User $viewer, iterable $baskets): array
    {
        return $this->ownSide->of($viewer, collect($baskets)->filter()->map(static fn (Checkout $basket): array => [$basket->payer_user_id, $basket->person_id])->values()->all());
    }
}
