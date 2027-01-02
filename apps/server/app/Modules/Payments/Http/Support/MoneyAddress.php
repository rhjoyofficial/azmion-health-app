<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

/** Every address of the finance pages, in one place. */
final class MoneyAddress
{
    public const string HOME = '/admin/money';

    public const string PAYMENTS = '/admin/money/payments';

    public const string HELD = '/admin/money/payments?filter[status]=on_hold';

    public const string REFUNDS = '/admin/money/refunds';

    public const string PAPERS = '/admin/money/papers';

    public const string WITHDRAWALS = '/admin/money/withdrawals';

    public const string BATCHES = '/admin/money/batches';

    public const string BANK_FILES = '/admin/money/bank-files';

    public const string DIFFERENCES = '/admin/money/differences';

    public const string DUES = '/admin/money/dues';

    public const string PAYOUTS = '/admin/money/wallet-payouts';

    public static function payment(string $id): string
    {
        return self::PAYMENTS."/{$id}";
    }

    /** @param 'release'|'refuse' $what */
    public static function held(string $paymentId, string $what): string
    {
        return self::payment($paymentId)."/{$what}";
    }

    /** @param 'approve'|'refuse'|'again'|'to-wallet'|'panel' $what */
    public static function refund(string $id, string $what): string
    {
        return self::REFUNDS."/{$id}/{$what}";
    }

    /** @param 'approve'|'refuse'|'account' $what */
    public static function approval(string $id, string $what): string
    {
        return self::HOME."/approvals/{$id}/{$what}";
    }

    public static function decideWithdrawal(string $id): string
    {
        return self::WITHDRAWALS."/{$id}/decide";
    }

    public static function batch(string $id): string
    {
        return self::BATCHES."/{$id}";
    }

    public static function payoutHold(string $doctorId): string
    {
        return self::HOME."/payout-holds/{$doctorId}";
    }

    public static function leftAccount(string $doctorId): string
    {
        return self::HOME."/left-doctors/{$doctorId}/account";
    }

    public static function lastPayout(string $doctorId): string
    {
        return self::HOME."/last-payouts/{$doctorId}";
    }

    public static function leftShare(string $earningId): string
    {
        return self::HOME."/left-shares/{$earningId}";
    }

    public static function solve(string $differenceId): string
    {
        return self::DIFFERENCES."/{$differenceId}/solve";
    }

    public static function openRequest(string $id): string
    {
        return self::REFUNDS."?request={$id}";
    }

    /** Support writes down what the payer of this basket said. */
    public static function askForPayer(string $checkoutId): string
    {
        return self::HOME."/checkouts/{$checkoutId}/refund-request";
    }

    public static function answerRequest(string $id): string
    {
        return self::HOME."/refund-requests/{$id}/answer";
    }

    public static function waiveDue(string $id): string
    {
        return self::DUES."/{$id}/waive";
    }

    public static function adjustWallet(string $userId): string
    {
        return self::HOME."/wallets/{$userId}/adjust";
    }

    /** @param 'ask'|'refuse'|'account'|'paid'|'panel' $what */
    public static function payout(string $id, string $what): string
    {
        return self::PAYOUTS."/{$id}/{$what}";
    }
}
