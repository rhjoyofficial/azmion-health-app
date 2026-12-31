<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Ledger\Book;
use App\Core\Ledger\ChartOfAccounts;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Modules\Payments\Contracts\DiscountParts;
use LogicException;

/**
 * Every movement of money as an entry: the table of plan-WP-13 decision 17, one method a line. Nobody else calls LedgerPoster for
 * taka. A method decides accounts and sides; how much is worked out by its caller, with one exception that must be the same
 * everywhere: "our line" (ours()).
 *
 * One entry per kind and source: a second call for the same thing is refused by the database. The ids are the sources of the plan.
 * Every method belongs into the transaction that writes the row of the thing, and returns the id of its entry.
 */
final class Postings
{
    public const string WALLET = '2200-patient-wallet';

    public const string WALLET_HELD = '2220-patient-wallet-held';

    /** All the money we still have to send back. */
    public const string OWED_BACK = '2210-refunds-owed';

    public const string OUR_REVENUE = '4110-consult-revenue';

    public const string OUR_CHARGE = '4100-platform-fee-revenue';

    /** What we owe a partner for paid orders, until it is paid out. */
    public const string PARTNER = '2300-partner-payable';

    private const string COMMISSION = '4140-service-commission';

    private const string BANK = '1000-bank';

    private const string DUES = '1200-patient-dues-receivable';

    private const string DOCTOR_WAITING = '2100-doctor-payable-pending';

    private const string DOCTOR_READY = '2110-doctor-payable-available';

    private const string DOCTOR_IN_PAYOUT = '2120-doctor-payable-in-payout';

    private const string GATEWAY_FEE = '5110-gateway-fee-expense';

    private const string DUES_WAIVED = '5120-fee-difference-expense';

    private const string DUTY_HOURS = '5140-duty-hours';

    private const string GOODWILL = '5150-goodwill';

    private const string TIERS = '5100-perk-discount-expense';

    private const string COUPONS = '5105-coupon-promo-expense';

    private const string TOKENS = '5130-token-reward-expense';

    public function __construct(private readonly LedgerPoster $ledger, private readonly LedgerAccounts $accounts) {}

    /** P1: a payment starts, its wallet part is put aside. */
    public function walletHeld(string $paymentId, string $payerId, int $taka): string
    {
        return $this->move(EntryKind::WalletHeld, 'payment', $paymentId, [self::WALLET, $payerId], [self::WALLET_HELD, $payerId], $taka);
    }

    /** P4: the payment came to nothing, the wallet part goes back. */
    public function walletReleased(string $paymentId, string $payerId, int $taka): string
    {
        return $this->move(EntryKind::WalletReleased, 'payment', $paymentId, [self::WALLET_HELD, $payerId], [self::WALLET, $payerId], $taka);
    }

    /**
     * P2 and P3: a consult is paid. The dues of the basket have taken their part of the purse before (duePaid()).
     *
     * With `pass_through` the money goes to the doctor and our charge at once, in one entry (decision 18).
     *
     * @param  int  $listTaka  the price before our discounts
     * @param  DiscountParts  $ours  what we pay of it (plan-WP-14 decision 3); the purse holds the rest
     * @return string the entry in which the doctor's share stands; without a share, that of the payment
     */
    public function consultPaid(string $checkoutId, int $listTaka, Purse $purse, ConsultShare $share, DiscountParts $ours = new DiscountParts): string
    {
        $debit = [...$this->fromPurse($purse, $listTaka - $ours->total()), ...$this->discounts($ours)];
        if ($share->passThrough) {
            return $this->post(EntryKind::CheckoutSettled, 'checkout', $checkoutId, $debit, [
                [self::DOCTOR_WAITING, $share->doctorId, $share->taka], [self::OUR_CHARGE, null, $listTaka - $share->taka],
            ]);
        }
        $paid = $this->post(EntryKind::CheckoutSettled, 'checkout', $checkoutId, $debit, [[self::OUR_REVENUE, null, $listTaka]]);

        return $share->taka === 0 ? $paid
            : $this->move(EntryKind::FeeSplit, 'checkout', $checkoutId, [self::OUR_REVENUE, null], [self::DOCTOR_WAITING, $share->doctorId], $share->taka);
    }

    /** An order at a partner is paid (plan-WP-22 decision 19): the partner's part and ours, in one entry. */
    public function sale(string $checkoutId, int $priceTaka, Purse $purse, string $partnerId, int $partnerTaka): string
    {
        return $this->post(EntryKind::ServiceOrder, 'checkout', $checkoutId, $this->fromPurse($purse, $priceTaka),
            [[self::PARTNER, $partnerId, $partnerTaka], [self::COMMISSION, null, $priceTaka - $partnerTaka]]);
    }

    /**
     * An order at a partner has ended and money goes back (plan-WP-22 decision 23), from both in the shares it came in.
     *
     * @param  int  $ofPartnerTaka  the partner's part of what goes back
     * @param  int  $fromPartnerTaka  what of that part still lies with us; the rest is goodwill
     */
    public function saleBack(string $orderId, string $partnerId, int $ofPartnerTaka, int $fromPartnerTaka, MoneyBack $back): string
    {
        return $this->post(EntryKind::Refund, 'service_order', $orderId, [[self::PARTNER, $partnerId, $fromPartnerTaka],
            [self::COMMISSION, null, $back->total() - $ofPartnerTaka], [self::GOODWILL, null, $ofPartnerTaka - $fromPartnerTaka]], $this->goingBack($back));
    }

    /** P5: the bank has money of a patient and it buys nothing. We owe it back. */
    public function moneyUnused(string $paymentId, string $clearingAccount, int $taka): string
    {
        return $this->move(EntryKind::PaymentUnused, 'payment', $paymentId, [$clearingAccount, null], [self::OWED_BACK, null], $taka);
    }

    /**
     * P6, P6b, P6c, P6d, P8: it is decided that money goes back for a consult.
     *
     * @param  'booking'|'refund_by_hand'|'booking_intervention'  $sourceType  the debt of a booking, the id made with a request by hand, or a pass to a cheaper doctor
     * @param  int  $doctorTaka  what is taken from the doctor (RefundParts)
     * @param  int  $leftToUsTaka  what this booking still leaves to us, read under the locks of this transaction
     * @return string|null null: nothing moves
     */
    public function refundDecided(string $sourceType, string $sourceId, ConsultShare $share, int $doctorTaka, int $leftToUsTaka, MoneyBack $back, ?string $by = null): ?string
    {
        if ($doctorTaka === 0 && $back->total() === 0) {
            return null;
        }
        [$debit, $credit] = $this->ours($share->ourAccount(), $back->total() - $doctorTaka, $leftToUsTaka);

        return $this->post(EntryKind::Refund, $sourceType, $sourceId,
            [[$share->released ? self::DOCTOR_READY : self::DOCTOR_WAITING, $share->doctorId, $doctorTaka], ...$debit], [...$credit, ...$this->goingBack($back)], $by);
    }

    /** P7: the bank says that the refund is done. */
    public function refundSent(string $refundId, string $clearingAccount, int $taka): string
    {
        return $this->move(EntryKind::RefundSent, 'refund', $refundId, [self::OWED_BACK, null], [$clearingAccount, null], $taka);
    }

    /** Decisions 23 and 25: what was to go to the bank goes into the wallet instead. The source is the refund row that does it. */
    public function refundIntoWallet(string $refundId, string $userId, int $taka): string
    {
        return $this->move(EntryKind::WalletAdjusted, 'refund', $refundId, [self::OWED_BACK, null], [self::WALLET, $userId], $taka);
    }

    /**
     * P9, P9b, P10: another doctor. The first one's share goes out, the new one's comes in, our line is the rest.
     *
     * @param  ConsultShare  $first  with what is still left of the share
     * @param  int  $leftToUsTaka  as in refundDecided(), without a difference that is just being paid
     * @param  array<string, int>  $dues  the difference kept as a due: login => taka
     * @param  Purse|null  $paid  the difference paid now; it is emptied
     * @param  MoneyBack|null  $back  the difference that goes back, for a cheaper doctor
     */
    public function doctorChanged(string $interventionId, ConsultShare $first, ConsultShare $new, int $leftToUsTaka, array $dues = [], ?Purse $paid = null, ?MoneyBack $back = null): string
    {
        $in = $paid === null ? [] : $this->fromPurse($paid, $paid->total());
        foreach ($dues as $userId => $taka) {
            $in[] = [self::DUES, $userId, $taka];
        }
        $need = $new->taka + ($back?->total() ?? 0) - $first->taka - array_sum(array_column($in, 2));
        [$debit, $credit] = $this->ours($first->ourAccount(), $need, $leftToUsTaka);

        return $this->post(EntryKind::FeeDifference, 'booking_intervention', $interventionId,
            [[self::DOCTOR_WAITING, $first->doctorId, $first->taka], ...$in, ...$debit],
            [[self::DOCTOR_WAITING, $new->doctorId, $new->taka], ...$credit, ...($back === null ? [] : $this->goingBack($back))]);
    }

    /** P11: a due is paid inside a basket. $ownerId is the login that owes it, whoever pays. */
    public function duePaid(string $dueId, string $ownerId, int $taka, Purse $purse): string
    {
        return $this->post(EntryKind::DueSettled, 'patient_due', $dueId, $this->fromPurse($purse, $taka), [[self::DUES, $ownerId, $taka]]);
    }

    /** P12: a due is waived. */
    public function dueWaived(string $dueId, string $ownerId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::DueWaived, 'patient_due', $dueId, [self::DUES_WAIVED, null], [self::DUES, $ownerId], $taka, $by);
    }

    /** P13: what is left of the share is ready for the doctor. */
    public function earningsReleased(string $earningId, string $doctorId, int $taka): string
    {
        return $this->move(EntryKind::EarningsReleased, 'doctor_earning', $earningId, [self::DOCTOR_WAITING, $doctorId], [self::DOCTOR_READY, $doctorId], $taka);
    }

    /** P14, first half: a withdrawal is approved. */
    public function withdrawalApproved(string $requestId, string $doctorId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::PayoutApproved, 'withdrawal_request', $requestId, [self::DOCTOR_READY, $doctorId], [self::DOCTOR_IN_PAYOUT, $doctorId], $taka, $by);
    }

    /** P14, second half: the bank has paid it. */
    public function payoutPaid(string $itemId, string $doctorId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::PayoutPaid, 'payout_item', $itemId, [self::DOCTOR_IN_PAYOUT, $doctorId], [self::BANK, null], $taka, $by);
    }

    /**
     * P15: an approved withdrawal is not paid.
     *
     * @param  'payout_item'|'withdrawal_request'  $sourceType  the request while it is in no batch
     */
    public function payoutRefused(string $sourceType, string $sourceId, string $doctorId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::PayoutFailed, $sourceType, $sourceId, [self::DOCTOR_IN_PAYOUT, $doctorId], [self::DOCTOR_READY, $doctorId], $taka, $by);
    }

    /** P15b: the bank sends a payout back that was marked paid. */
    public function payoutReturned(string $itemId, string $doctorId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::PayoutFailed, 'payout_item', $itemId, [self::BANK, null], [self::DOCTOR_READY, $doctorId], $taka, $by);
    }

    /** P16: the hours of a duty shift. */
    public function shiftPay(string $earningId, string $doctorId, int $taka): string
    {
        return $this->move(EntryKind::ShiftPay, 'doctor_earning', $earningId, [self::DUTY_HOURS, null], [self::DOCTOR_WAITING, $doctorId], $taka);
    }

    /** P17: the payment company pays us and keeps its fee. One entry a file. */
    public function bankPaidUs(string $importId, string $clearingAccount, int $bankTaka, int $feeTaka): string
    {
        return $this->post(EntryKind::GatewaySettlement, 'settlement_import', $importId,
            [[self::BANK, null, $bankTaka], [self::GATEWAY_FEE, null, $feeTaka]], [[$clearingAccount, null, $bankTaka + $feeTaka]]);
    }

    /** P18: wallet money goes out: agreed. */
    public function walletPayoutAgreed(string $payoutId, string $userId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::WalletPayout, 'wallet_payout', $payoutId, [self::WALLET, $userId], [self::OWED_BACK, null], $taka, $by);
    }

    /** P18: sent. To a card through $clearingAccount; null: to an account, from our bank. */
    public function walletPayoutSent(string $payoutId, ?string $clearingAccount, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::WalletPayoutSent, 'wallet_payout', $payoutId, [self::OWED_BACK, null], [$clearingAccount ?? self::BANK, null], $taka, $by);
    }

    /** P18: it did not arrive, the money is in the wallet again. */
    public function walletPayoutFailed(string $payoutId, string $userId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::WalletPayoutFailed, 'wallet_payout', $payoutId, [self::OWED_BACK, null], [self::WALLET, $userId], $taka, $by);
    }

    /** P15b for wallet money: sent, and days later it came back to our bank. */
    public function walletPayoutReturned(string $payoutId, string $userId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::WalletPayoutFailed, 'wallet_payout', $payoutId, [self::BANK, null], [self::WALLET, $userId], $taka, $by);
    }

    /** P19: goodwill by hand. $sourceId is made with the request and kept in the audit row. */
    public function goodwill(string $sourceId, string $userId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::WalletAdjusted, 'wallet_adjustment', $sourceId, [self::GOODWILL, null], [self::WALLET, $userId], $taka, $by);
    }

    /** P19 the other way: what was put into a wallet by mistake goes out of it again. */
    public function walletCorrected(string $sourceId, string $userId, int $taka, ?string $by = null): string
    {
        return $this->move(EntryKind::WalletAdjusted, 'wallet_adjustment', $sourceId, [self::WALLET, $userId], [self::GOODWILL, null], $taka, $by);
    }

    /**
     * "Our line" of P6 to P10: what is missing on the debit side is ours, but only as much as this booking still leaves to us; the rest
     * is goodwill. No booking takes from our revenue what another one left there. Too much on the debit side is revenue.
     *
     * @return array{0: list<array{string, string|null, int}>, 1: list<array{string, string|null, int}>} debit, credit
     */
    private function ours(string $ourAccount, int $need, int $leftToUs): array
    {
        if ($need <= 0) {
            return [[], [[$ourAccount, null, -$need]]];
        }
        $ours = min($need, max(0, $leftToUs));

        return [[[$ourAccount, null, $ours], [self::GOODWILL, null, $need - $ours]], []];
    }

    /** @return list<array{string, string|null, int}> */
    private function goingBack(MoneyBack $back): array
    {
        $lines = [];
        foreach ($back->dues as $userId => $taka) {
            $lines[] = [self::DUES, $userId, $taka];
        }
        $lines[] = [self::OWED_BACK, null, $back->owedTaka];
        foreach ($back->wallets as $userId => $taka) {
            $lines[] = [self::WALLET, $userId, $taka];
        }

        return [...$lines, ...$this->discounts($back->discounts)];
    }

    /** @return list<array{string, string|null, int}> */
    private function discounts(DiscountParts $parts): array
    {
        return [[self::TIERS, null, $parts->tierTaka], [self::COUPONS, null, $parts->couponTaka], [self::TOKENS, null, $parts->tokenTaka]];
    }

    /** @return list<array{string, string|null, int}> */
    private function fromPurse(Purse $purse, int $taka): array
    {
        $lines = [];
        foreach ($purse->take($taka) as $code => $part) {
            $lines[] = [$code, ChartOfAccounts::ownerType($code) === 'user' ? $purse->payerId : null, $part];
        }

        return $lines;
    }

    /**
     * @param  array{string, string|null}  $debit
     * @param  array{string, string|null}  $credit
     */
    private function move(EntryKind $kind, string $sourceType, string $sourceId, array $debit, array $credit, int $taka, ?string $by = null): string
    {
        return $this->post($kind, $sourceType, $sourceId, [[...$debit, $taka]], [[...$credit, $taka]], $by);
    }

    /**
     * Lines of 0 are left out.
     *
     * @param  list<array{string, string|null, int}>  $debit  account code, owner, taka
     * @param  list<array{string, string|null, int}>  $credit
     */
    private function post(EntryKind $kind, string $sourceType, string $sourceId, array $debit, array $credit, ?string $by = null): string
    {
        $lines = [];
        foreach ($debit as [$code, $owner, $taka]) {
            $lines[] = $taka === 0 ? null : JournalLine::debit($this->account($code, $owner), $taka);
        }
        foreach ($credit as [$code, $owner, $taka]) {
            $lines[] = $taka === 0 ? null : JournalLine::credit($this->account($code, $owner), $taka);
        }

        return $this->ledger->post(Book::MoneyBdt, $kind, $sourceType, $sourceId, array_values(array_filter($lines)), createdBy: $by)->id;
    }

    private function account(string $code, ?string $owner): string
    {
        $type = ChartOfAccounts::ownerType($code);

        return match (true) {
            $type === null => $this->accounts->shared($code),
            $owner === null => throw new LogicException("{$code} needs an owner"),
            default => $this->accounts->forOwner($code, $type, $owner),
        };
    }
}
