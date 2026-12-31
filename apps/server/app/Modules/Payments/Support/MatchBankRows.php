<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Models\WalletPayout;
use Illuminate\Support\Collection;

/**
 * Finds our side of each line of the bank's file (plan-WP-13 decisions 41 and 43). A payment and a refund are matched once, over all files; a
 * second line about the same one is "twice". Reads only; some questions for a whole piece of the file, none for one line.
 */
final class MatchBankRows
{
    private const array PAID = [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded];

    /** Sent, or gone for sure. */
    private const array SENT = [RefundStatus::Initiated, RefundStatus::Succeeded];

    /** @var array<string, true> what a line before this one was about */
    private array $taken = [];

    /**
     * @param  list<BankRow>  $rows
     * @return list<array{row: BankRow, status: string, payment_id: string|null, refund_id: string|null, wallet_payout_id: string|null, kind: DifferenceKind|null, expected: int, isOpenHere: bool}>
     */
    public function of(string $gateway, array $rows): array
    {
        $numbers = array_values(array_unique(array_map(static fn (BankRow $row): string => $row->number, $rows)));
        $payments = Payment::query()->where('gateway', $gateway)->whereIn('tran_id', $numbers)->get()->keyBy('tran_id');
        $back = $this->moneyBack($rows, $numbers, $payments);
        $this->remember($payments, $back);

        return array_map(fn (BankRow $row): array => $row->isRefund() ? $this->refund($row, $payments, $back) : $this->payment($row, $payments->get($row->number)), $rows);
    }

    /** @return array{row: BankRow, status: string, payment_id: string|null, refund_id: null, wallet_payout_id: null, kind: DifferenceKind|null, expected: int, isOpenHere: bool} */
    private function payment(BankRow $row, ?Payment $payment): array
    {
        $answer = ['row' => $row, 'payment_id' => $payment?->id, 'refund_id' => null, 'wallet_payout_id' => null, 'expected' => 0, 'isOpenHere' => false];
        if ($payment === null) {
            return [...$answer, 'status' => 'missing_payment', 'kind' => DifferenceKind::BankOnly];
        }
        if (! in_array(PaymentStatus::from($payment->status), self::PAID, true)) {
            return [...$answer, 'status' => 'missing_payment', 'kind' => DifferenceKind::BankOnly, 'isOpenHere' => true];
        }
        $answer['expected'] = $payment->confirmed_paisa ?? $payment->amount_taka * 100;
        if (isset($this->taken[$payment->id])) {
            return [...$answer, 'status' => 'duplicate', 'kind' => DifferenceKind::Twice];
        }
        if ($answer['expected'] !== $row->amountPaisa) {
            return [...$answer, 'status' => 'amount_mismatch', 'kind' => DifferenceKind::Amount];
        }
        $this->taken[$payment->id] = true;

        return [...$answer, 'status' => 'matched', 'kind' => null];
    }

    /**
     * @param  Collection<string, Payment>  $payments
     * @param  Collection<int, Refund|WalletPayout>  $back
     * @return array{row: BankRow, status: string, payment_id: string|null, refund_id: string|null, wallet_payout_id: string|null, kind: DifferenceKind|null, expected: int, isOpenHere: bool}
     */
    private function refund(BankRow $row, Collection $payments, Collection $back): array
    {
        $payment = $payments->get($row->number);
        // An earlier try that was paid late: the try that ended with its number at the bank is meant too (RecordRefundAnswer::arrivedEarlier).
        $numbers = [$row->number, ...$back->where('gateway_refund_no', $row->number)->pluck('gateway_refund_ref')->filter()];
        $about = $back->filter(static fn (Refund|WalletPayout $one): bool => $one->gateway_refund_no === $row->number || in_array($one->gateway_refund_ref, $numbers, true)
            || ($payment !== null && $one->payment_id === $payment->id));
        $free = $about->reject(fn (Refund|WalletPayout $one): bool => isset($this->taken[$one->id]));
        $equal = $free->first(static fn (Refund|WalletPayout $one): bool => self::sentPaisa($one) === -$row->amountPaisa);
        $one = $equal ?? $free->first() ?? $about->first();
        $answer = ['row' => $row, 'payment_id' => $one->payment_id ?? $payment?->id, 'refund_id' => $one instanceof Refund ? $one->id : null,
            'wallet_payout_id' => $one instanceof WalletPayout ? $one->id : null, 'expected' => $one === null ? 0 : -self::sentPaisa($one), 'isOpenHere' => false];

        if ($equal !== null) {
            $this->taken[$equal->id] = true;

            return [...$answer, 'status' => 'matched', 'kind' => null];
        }

        return [...$answer, 'status' => match (true) {
            $one === null => 'missing_payment',
            $free->isEmpty() => 'duplicate',
            default => 'amount_mismatch',
        }, 'kind' => DifferenceKind::RefundAmount];
    }

    /**
     * What we sent to the bank; 0: nothing left us. The whole part for the card is sent, never less (OpenRefund::decide; RefundStoriesTest looks
     * at it after every step). `to_send_taka` says what is still to go, so it is 0 after the arrival.
     */
    private static function sentPaisa(Refund|WalletPayout $one): int
    {
        $isSent = in_array(RefundStatus::tryFrom($one->status), self::SENT, true);

        return match (true) {
            ! $isSent => 0,
            $one instanceof Refund => $one->cash_taka * 100,
            default => $one->amount_taka * 100,
        };
    }

    /**
     * Refunds and wallet money to a card, by their number at the bank or by the number of their payment.
     *
     * @param  list<BankRow>  $rows
     * @param  list<string>  $numbers
     * @param  Collection<string, Payment>  $payments
     * @return Collection<int, Refund|WalletPayout> oldest first
     */
    private function moneyBack(array $rows, array $numbers, Collection $payments): Collection
    {
        /** @var Collection<int, Refund|WalletPayout> $found */
        $found = new Collection;
        if (array_filter($rows, static fn (BankRow $row): bool => $row->isRefund()) === []) {
            return $found;
        }
        foreach ([Refund::query(), WalletPayout::query()] as $query) {
            foreach (['gateway_refund_no' => $numbers, 'gateway_refund_ref' => $numbers, 'payment_id' => $payments->pluck('id')->all()] as $column => $values) {
                // Three questions, each with its own index.
                $found = $found->concat((clone $query)->whereIn($column, $values)->get());
            }
        }

        // Our number of an earlier try leads to the try that took over its number at the bank.
        $taken = $found->whereInstanceOf(Refund::class)->where('status', RefundStatus::Failed->value)->pluck('gateway_refund_ref')->filter()->diff($numbers)->all();
        if ($taken !== []) {
            $found = $found->concat(Refund::query()->whereIn('gateway_refund_ref', $taken)->get());
        }

        return $found->unique('id')->sortBy('id')->values();
    }

    /**
     * @param  Collection<string, Payment>  $payments
     * @param  Collection<int, Refund|WalletPayout>  $back
     */
    private function remember(Collection $payments, Collection $back): void
    {
        $rows = SettlementRow::query()->where('match_status', 'matched')->where(static fn ($query) => $query
            ->where(static fn ($paid) => $paid->where('kind', 'payment')->whereIn('payment_id', $payments->pluck('id')))
            ->orWhereIn('refund_id', $back->whereInstanceOf(Refund::class)->pluck('id'))
            ->orWhereIn('wallet_payout_id', $back->whereInstanceOf(WalletPayout::class)->pluck('id')))->get(['kind', 'payment_id', 'refund_id', 'wallet_payout_id']);
        foreach ($rows as $row) {
            $id = $row->refund_id ?? $row->wallet_payout_id ?? $row->payment_id;
            if ($id !== null) {
                $this->taken[$id] = true;
            }
        }
    }
}
