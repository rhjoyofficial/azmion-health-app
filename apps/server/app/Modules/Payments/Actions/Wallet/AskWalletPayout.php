<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Core\Audit\AuditLogger;
use App\Core\Ledger\NegativeBalance;
use App\Core\Notify\NotificationLink;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Jobs\SendWalletPayoutJob;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\FeeDifferencePurpose;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutAccount;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Payments\Support\WalletBalance;
use App\Modules\Payments\Support\WalletOut;
use Illuminate\Support\Facades\DB;

/**
 * The owner of a wallet asks for money out of it (plan-WP-13 decision 29). Three steps, in this order:
 *
 *   1. what this login owes us is paid from the wallet, each due with a basket of its own;
 *   2. what came from a card or a bKash number goes back there. It leaves the wallet here and now (P18), and is sent after the commit;
 *   3. the rest is asked for with an account. It stays in the wallet until two people have agreed (DecideWalletPayout).
 *
 * Locks: the login (2), the baskets of the cards (9), their payments (11), the new rows (12), the books (15).
 */
final class AskWalletPayout
{
    public function __construct(
        private readonly WalletOut $out,
        private readonly WalletBalance $wallet,
        private readonly StartPayment $start,
        private readonly TwoPeople $people,
        private readonly Baskets $baskets,
        private readonly Postings $postings,
        private readonly MoneyNotices $notices,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  PayoutAccount|null  $account  needed when the cards cannot take it all
     * @return list<WalletPayout>
     *
     * @throws PaymentProblem payout_runs, due_in_basket, dues_first (409), too_much, account_needed (422)
     */
    public function handle(User $payer, int $taka, ?PayoutAccount $account = null): array
    {
        $this->assertPossible($payer, $taka, $account);
        foreach ($this->out->dues($payer->id) as $due) {
            $this->start->handle($payer, FeeDifferencePurpose::TYPE, $due->id, useWallet: true, shownTaka: 0);
        }

        try {
            return DB::transaction(fn (): array => $this->ask($payer, $taka, $account), 3);
        } catch (NegativeBalance) {
            // Something that does not hold the login took wallet money between our look and our entry.
            throw self::tooMuch($this->out->mostTaka($payer->id));
        }
    }

    /** Asked before the dues are paid, so that a no changes nothing. */
    private function assertPossible(User $payer, int $taka, ?PayoutAccount $account): void
    {
        if ($this->out->isRunning($payer->id)) {
            throw new PaymentProblem('payout_runs');
        }
        $dues = $this->out->dues($payer->id);
        if ($dues->contains(static fn (PatientDue $due): bool => $due->in_checkout_id !== null)) {
            throw new PaymentProblem('due_in_basket');
        }
        if ($dues->sum('owed_taka') > $this->wallet->free($payer->id)) {
            throw new PaymentProblem('dues_first');
        }
        $most = $this->out->mostTaka($payer->id);
        if ($taka < 1 || $taka > $most) {
            throw self::tooMuch($most);
        }
        $rest = WalletOut::split($taka, $this->out->toCards($payer->id))['account'];
        if ($rest > 0 && $account === null) {
            throw new PaymentProblem('account_needed', 422, 'account', ['taka' => $rest]);
        }
    }

    /** @return list<WalletPayout> */
    private function ask(User $payer, int $taka, ?PayoutAccount $account): array
    {
        $this->people->lockPayers([$payer->id]);
        $this->assertPossible($payer, $taka, $account);
        if ($this->out->dues($payer->id)->isNotEmpty()) {
            throw new PaymentProblem('dues_first');
        }
        $this->baskets->lockPayments($this->baskets->lock(Payment::query()->whereKey(array_keys($this->out->toCards($payer->id)))->pluck('checkout_id')->all())->modelKeys());
        // Read again: what a card gave and got back changes only under its basket.
        $parts = WalletOut::split($taka, $this->out->toCards($payer->id));
        $rows = [];
        foreach ($parts['cards'] as $paymentId => $part) {
            $rows[] = $this->toCard($payer, $paymentId, $part);
        }
        if ($parts['account'] > 0) {
            $rows[] = $this->toAccount($payer, $parts['account'], $account ?? throw new PaymentProblem('account_needed', 422, 'account', ['taka' => $parts['account']]));
        }

        return $rows;
    }

    private function toCard(User $payer, string $paymentId, int $taka): WalletPayout
    {
        $row = new WalletPayout(['user_id' => $payer->id, 'amount_taka' => $taka, 'payment_id' => $paymentId, 'status' => 'approved']);
        $row->id = $row->newUniqueId();
        $row->forceFill(['agreed_entry_id' => $this->postings->walletPayoutAgreed($row->id, $payer->id, $taka, $payer->id)])->save();
        $this->audit->audit('wallet_payout.asked', $row, after: ['amount_taka' => $taka, 'payment_id' => $paymentId, 'status' => $row->status]);
        $id = $row->id;
        DB::afterCommit(static fn () => SendWalletPayoutJob::dispatch($id));
        DB::afterCommit(fn () => $this->notices->wallet($payer->id, MoneyNotices::PAYOUT_SENT, $id));

        return $row;
    }

    private function toAccount(User $payer, int $taka, PayoutAccount $account): WalletPayout
    {
        $row = WalletPayout::query()->create(['user_id' => $payer->id, 'amount_taka' => $taka, 'status' => 'requested', 'account_name' => $account->name,
            'account_enc' => $account->toText(), 'account_last4' => $account->lastFour(),
            // The same time a doctor's new account has to wait: the owner of a stolen login hears of it on every channel and can stop it.
            'pay_after' => $this->clock->now()->addHours($this->settings->int('payouts.bank_change_cooloff_hours'))]);
        $this->audit->audit('wallet_payout.asked', $row, after: ['amount_taka' => $taka, 'account_last4' => $row->account_last4, 'status' => $row->status]);
        $id = $row->id;
        SecurityNotices::sendAfterCommit($payer, 'security.wallet_payout_asked');
        DB::afterCommit(fn () => $this->notices->finance(MoneyRights::OF_KIND[DecideWalletPayout::KIND], MoneyNotices::FOR_FINANCE_REQUEST, new NotificationLink('wallet_payout', $id)));

        return $row;
    }

    private static function tooMuch(int $most): PaymentProblem
    {
        return new PaymentProblem('too_much', 422, 'taka', ['left_taka' => $most]);
    }
}
