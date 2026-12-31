<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\ErasureBlocker;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\SaleDebts;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\FeeDifferencePurpose;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Nobody is deleted while money of theirs is on its way (plan-WP-13 decision 48): the bank still has a question open, a payment is held, money
 * came for nothing and has no refund that lives, the last try of a refund has not arrived, a cancelled booking owes money that has no refund
 * yet, wallet money of theirs is on its way out, or a second person has to answer about their money. Each of them ends: by itself, or by a decision of the office.
 *
 * It counts more than the list of the night (SumLists::owedBack) on purpose. A refund that failed and has no next try must not happen; there
 * the night has to find a difference with the books, and it would not if it counted the row too.
 */
final class MoneyUnderWayBlocker implements ErasureBlocker
{
    public const string WORD = 'money_under_way';

    public function __construct(private readonly BookingDebts $bookings, private readonly SaleDebts $sales) {}

    public function blocks(string $personId): ?string
    {
        $login = static fn (): Builder => DB::table('persons')->select('user_id')->where('id', $personId)->whereNotNull('user_id');
        $baskets = static fn (): Builder => DB::table('checkouts')->select('id')->where('person_id', $personId)->orWhereIn('payer_user_id', $login());
        $isUnderWay = DB::table('payments')->whereIn('checkout_id', $baskets())->whereIn('status', [...PaymentStatus::ATTEMPT, PaymentStatus::OnHold->value])->exists()
            || DB::table('payments')->whereIn('checkout_id', $baskets())->whereNotNull('unused_entry_id')->where('status', PaymentStatus::Paid->value)
                ->whereNotExists(static fn (Builder $refund) => $refund->from('refunds')->whereColumn('refunds.payment_id', 'payments.id')->whereIn('refunds.status', RefundStatus::LIVE))->exists()
            || Refund::lastTries()->whereIn('checkout_id', $baskets())->where('status', '!=', RefundStatus::Succeeded->value)->exists()
            || DB::table('money_approvals')->whereIn('beneficiary_user_id', $login())->where('status', 'pending')->exists()
            || DB::table('wallet_payouts')->whereIn('user_id', $login())->whereNull('ended_at')->exists()
            || $this->bookings->isAnyWaiting($this->paidBookings($baskets()))
            || $this->sales->isAnyWaiting($this->paidOrders($baskets()));

        return $isUnderWay ? self::WORD : null;
    }

    /** @return list<string> the orders at a partner that these baskets paid for */
    private function paidOrders(Builder $baskets): array
    {
        return array_values(DB::table('checkouts')->whereIn('id', $baskets)->where('purpose_type', 'service_order')->whereIn('status', CheckoutStatus::BOUGHT)
            ->pluck('purpose_id')->map(strval(...))->all());
    }

    /** @return list<string> the bookings these baskets paid for, whole or by a due */
    private function paidBookings(Builder $baskets): array
    {
        $ids = DB::table('checkouts')->whereIn('id', $baskets)->where('purpose_type', 'booking')->whereIn('status', CheckoutStatus::BOUGHT)->pluck('purpose_id')
            ->merge(DB::table('checkouts')->join('booking_interventions', 'booking_interventions.id', '=', 'checkouts.purpose_id')->whereIn('checkouts.id', $baskets)
                ->where('checkouts.purpose_type', FeeDifferencePurpose::TYPE)->whereIn('checkouts.status', CheckoutStatus::BOUGHT)->pluck('booking_interventions.booking_id'))
            ->merge(DB::table('patient_dues')->whereIn('paid_checkout_id', $baskets)->where('status', 'paid')->pluck('booking_id'));

        return array_values($ids->filter()->map(strval(...))->unique()->all());
    }
}
