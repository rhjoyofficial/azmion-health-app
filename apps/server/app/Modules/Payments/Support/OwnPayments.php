<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Ledger\OwnerEntries;
use App\Models\User;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "My payments" (plan-WP-13 decisions 26 and 49): the baskets of one login, newest first. Only the login that paid reads them, whoever
 * the consult was for, and it still does when its access to that person has ended: it is their money. No line names a doctor or a person.
 */
final class OwnPayments
{
    /** The account of what a patient owes us. */
    private const string DUES = '1200-patient-dues-receivable';

    public function __construct(private readonly OwnerEntries $entries) {}

    /** @return Paginated<OwnPayment> */
    public function page(User $payer, ListQuery $list): Paginated
    {
        return $list->defaultSort('-created_at')->cursor(self::query($payer)->with(['payments', 'refunds']))->through($this->read(...));
    }

    /** @throws NotFoundHttpException no such payment, or somebody else's */
    public function open(User $payer, string $checkoutId): OwnPayment
    {
        return $this->read((Str::isUuid($checkoutId) ? self::query($payer)->with(['payments', 'refunds'])->find($checkoutId) : null) ?? throw new NotFoundHttpException);
    }

    /** The last request for money back of this basket. */
    public function lastRequest(string $checkoutId): ?RefundRequest
    {
        return RefundRequest::query()->where('checkout_id', $checkoutId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * What was taken off an open due of the payer by each refund: it stands in the entry of the decision, not on the row.
     *
     * @param  Collection<int, Refund>  $refunds
     * @return array<string, int> refund id => taka; two refunds of one decision show it once
     */
    public function netted(Collection $refunds, string $payerId): array
    {
        $first = $refunds->whereNotNull('debt_entry_id')->sortBy('id')->unique('debt_entry_id')->pluck('id', 'debt_entry_id')->all();
        $netted = [];
        foreach ($this->entries->on(self::DUES, $payerId, array_keys($first)) as $entryId => $taka) {
            $netted[$first[$entryId]] = max(0, -$taka);
        }

        return $netted;
    }

    /** @return Builder<Checkout> */
    private static function query(User $payer): Builder
    {
        return Checkout::query()->where('payer_user_id', $payer->id);
    }

    private function read(Checkout $basket): OwnPayment
    {
        $came = $basket->payments->filter(static fn (Payment $one): bool => in_array($one->status, PaymentStatus::HAS_MONEY, true));
        $isBought = in_array($basket->status, CheckoutStatus::BOUGHT, true);
        // Each try for the same money is a row of its own: the last one of a chain says where the money is.
        $followed = $basket->refunds->pluck('retry_of_id')->filter()->all();
        // A no of the second person promises nothing, so it is not shown.
        $refunds = $basket->refunds->reject(static fn (Refund $one): bool => $one->status === RefundStatus::Rejected->value || in_array($one->id, $followed, true))->sortBy('id')->values();

        return new OwnPayment(
            basket: $basket,
            state: self::state($basket, $isBought, $came),
            totalTaka: $isBought || $came->isNotEmpty() ? $came->sum('amount_taka') + ($isBought ? $basket->wallet_used_taka : 0) : $basket->total_taka + $basket->wallet_used_taka,
            backTaka: $refunds->reject(static fn (Refund $one): bool => $one->status === RefundStatus::Requested->value)->sum('amount_taka'),
            refunds: $refunds,
        );
    }

    /**
     * @param  Collection<int, Payment>  $came  with money on them
     * @return 'under_way'|'held'|'unused'|'not_paid'|'paid'|'free'|'partially_refunded'|'refunded'
     */
    private static function state(Checkout $basket, bool $isBought, Collection $came): string
    {
        return match (true) {
            $isBought => match (CheckoutStatus::from($basket->status)) {
                CheckoutStatus::Free => 'free',
                CheckoutStatus::PartiallyRefunded => 'partially_refunded',
                CheckoutStatus::Refunded => 'refunded',
                default => 'paid',
            },
            $came->contains(static fn (Payment $one): bool => $one->status === PaymentStatus::OnHold->value && $one->hold_reason === HoldReason::Risk->value) => 'held',
            // Another sum or currency than ours, too: it buys nothing and goes back.
            $came->contains(static fn (Payment $one): bool => $one->unused_reason !== null || $one->status === PaymentStatus::OnHold->value) => 'unused',
            $basket->status === CheckoutStatus::AwaitingPayment->value => 'under_way',
            default => 'not_paid',
        };
    }
}
