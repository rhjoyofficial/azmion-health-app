<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\ErasureBlocker;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\RefundStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Nobody is deleted while money of theirs is on its way (plan-WP-13 decision 48): the bank still has a question open, a payment is held, money
 * came for nothing and has no refund yet, a refund has no end, or a second person has to answer about their money. Each of them ends: by itself, or by a decision of the office.
 */
final class MoneyUnderWayBlocker implements ErasureBlocker
{
    public const string WORD = 'money_under_way';

    /** Neither at an end nor rejected. */
    private const array REFUNDS = [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Initiated->value];

    public function blocks(string $personId): ?string
    {
        $login = static fn (): Builder => DB::table('persons')->select('user_id')->where('id', $personId)->whereNotNull('user_id');
        $baskets = static fn (): Builder => DB::table('checkouts')->select('id')->where('person_id', $personId)->orWhereIn('payer_user_id', $login());
        $isUnderWay = DB::table('payments')->whereIn('checkout_id', $baskets())->whereIn('status', [...PaymentStatus::ATTEMPT, PaymentStatus::OnHold->value])->exists()
            || DB::table('payments')->whereIn('checkout_id', $baskets())->whereNotNull('unused_entry_id')->where('status', PaymentStatus::Paid->value)
                ->whereNotExists(static fn (Builder $refund) => $refund->from('refunds')->whereColumn('refunds.payment_id', 'payments.id'))->exists()
            || DB::table('refunds')->whereIn('checkout_id', $baskets())->whereIn('status', self::REFUNDS)->exists()
            || DB::table('money_approvals')->whereIn('beneficiary_user_id', $login())->where('status', 'pending')->exists();

        return $isUnderWay ? self::WORD : null;
    }
}
