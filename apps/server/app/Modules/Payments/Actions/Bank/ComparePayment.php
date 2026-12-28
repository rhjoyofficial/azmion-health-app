<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Bank;

use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\Differences;

/**
 * Holds one payment against what the bank says about its number (plan-WP-13 decision 41). It books nothing and settles nothing: money we do
 * not know goes to CheckPaymentJob, which asks in full. It stands on the list as `bank_only` only when it is with the bank for a day and
 * still not settled here: then that way was tried and failed.
 */
final class ComparePayment
{
    private const int TIME_TO_SETTLE_HOURS = 24;

    private const array KINDS = [DifferenceKind::BankOnly, DifferenceKind::OursOnly, DifferenceKind::Amount, DifferenceKind::Twice];

    public function __construct(private readonly Differences $differences, private readonly Clock $clock) {}

    /**
     * @param  Payment  $asked  as it was before the bank was asked
     * @param  list<BankTry>  $tries  every try the bank knows under its number
     */
    public function handle(Payment $asked, array $tries): void
    {
        $payment = Payment::query()->findOrFail($asked->id);
        if ([$payment->status, $payment->gateway_bank_tran_id] !== [$asked->status, $asked->gateway_bank_tran_id]) {
            return; // Settled meanwhile: the answer is older than the row. The next night compares it.
        }
        $about = ['payment_id' => $payment->id];
        $valid = array_values(array_filter($tries, static fn (BankTry $try): bool => $try->state === BankState::Valid));
        /** @var array<string, string> $known number of the bank => status of its row here */
        $known = Payment::query()->where('gateway', $payment->gateway)->whereIn('gateway_bank_tran_id', array_column($valid, 'bankTranId'))->pluck('status', 'gateway_bank_tran_id')->all();
        $strange = array_values(array_filter($valid, static fn (BankTry $try): bool => ! isset($known[(string) $try->bankTranId])));
        $sum = array_sum(array_map(self::paisa(...), $valid));

        $kinds = [];
        if ($strange !== []) {
            CheckPaymentJob::dispatch($payment->id)->afterCommit();
            $settleBy = $this->clock->now()->subHours(self::TIME_TO_SETTLE_HOURS);
            if (array_any($strange, static fn (BankTry $try): bool => ($try->at ?? $payment->created_at)->lessThanOrEqualTo($settleBy))) {
                $kinds[] = DifferenceKind::BankOnly;
                $this->differences->see(DifferenceKind::BankOnly, $about, $sum - array_sum(array_map(self::paisa(...), $strange)), $sum);
            }
        }
        if (count(array_filter($known, static fn (string $status): bool => $status !== PaymentStatus::Refunded->value)) > 1) {
            $kinds[] = DifferenceKind::Twice;
            $this->differences->see(DifferenceKind::Twice, $about, $payment->amount_taka * 100, $sum);
        }
        if (in_array($payment->status, PaymentStatus::HAS_MONEY, true)) {
            $own = array_find($valid, static fn (BankTry $try): bool => $try->bankTranId === $payment->gateway_bank_tran_id);
            $kinds = [...$kinds, ...$this->ownMoney($payment, $own)];
        }
        $this->differences->gone(array_values(array_filter(self::KINDS, static fn (DifferenceKind $kind): bool => ! in_array($kind, $kinds, true))), $about);

        if (in_array($payment->status, PaymentStatus::PAID, true)) {
            // Not a change of the payment: no new updated_at, and nobody hears of it.
            Payment::query()->whereKey($payment->id)->toBase()->update(['compared_at' => $this->clock->now()->utc()->format('Y-m-d H:i:s.uP')]);
        }
    }

    /** @return list<DifferenceKind> what does not agree about the money that is recorded on this row */
    private function ownMoney(Payment $payment, ?BankTry $own): array
    {
        $about = ['payment_id' => $payment->id];
        $asked = $payment->amount_taka * 100;
        $confirmed = $payment->confirmed_paisa ?? $asked;
        if ($own === null) {
            $this->differences->see(DifferenceKind::OursOnly, $about, $confirmed, 0);

            return [DifferenceKind::OursOnly];
        }
        $found = self::paisa($own);
        if ($found === $asked) {
            return [];
        }
        // What the bank said when it was settled is not news: that has its row since then, or a person closed it.
        $found === $confirmed ? $this->differences->seenAgain(DifferenceKind::Amount, $about) : $this->differences->see(DifferenceKind::Amount, $about, $asked, $found);

        return [DifferenceKind::Amount];
    }

    /** Of another currency not one taka came. */
    private static function paisa(BankTry $try): int
    {
        return $try->currency === 'BDT' ? $try->paisa : 0;
    }
}
