<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Core\Audit\AuditLogger;
use App\Core\Ledger\NegativeBalance;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutAccount;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Wallet money that goes to an account by hand (plan-WP-13 decision 29). Always two people: that it is paid, and that it did not arrive or
 * came back, because each of these moves the money. Between the two, one person pays it in the bank and types the reference.
 *
 * Locks: the login (2), the payout (12), the books (15).
 */
final class DecideWalletPayout
{
    /** `money_approvals.kind` */
    public const string KIND = 'wallet_payout';

    /** What can be asked for => the state it needs. */
    private const array ASKS = ['pay' => 'requested', 'failed' => 'approved', 'returned' => 'paid'];

    public function __construct(
        private readonly TwoPeople $people,
        private readonly Postings $postings,
        private readonly MoneyNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'pay'|'failed'|'returned'  $what
     * @param  string  $note  10 letters or more
     *
     * @throws PaymentProblem nothing_waits, own_money, waits_already (409)
     * @throws AuthorizationException
     */
    public function ask(User $by, string $payoutId, string $what, string $note): MoneyApproval
    {
        return DB::transaction(function () use ($by, $payoutId, $what, $note): MoneyApproval {
            $row = $this->locked($payoutId);
            $this->people->assertNotOwn($by, $row->user_id);
            $this->assertStands($row, $what);

            return $this->people->ask(self::KIND, $row->id, $row->amount_taka, $by, $note, $row->user_id, payload: self::facts($row, $what));
        }, 3);
    }

    /**
     * The second person. A no to "pay" ends the request; the money never left the wallet.
     *
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not, wallet_too_low (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        try {
            DB::transaction(function () use ($by, $asked, $agrees): void {
                $payout = $this->locked($asked->subject_id);
                $row = $this->people->decide($asked->id, $by, $agrees);
                $what = (string) ($row->payload['what'] ?? '');
                if (! $agrees) {
                    if ($what === 'pay' && $payout->status === 'requested') {
                        $this->end($payout, 'refused', MoneyNotices::PAYOUT_REFUSED);
                    }

                    return;
                }
                $this->assertStands($payout, $what);
                if (TwoPeople::hash($row->payload) !== TwoPeople::hash(self::facts($payout, $what))) {
                    throw new PaymentProblem('nothing_waits');
                }
                match ($what) {
                    'pay' => $this->agree($payout, $by),
                    'failed' => $this->end($payout, 'failed', MoneyNotices::PAYOUT_BACK, $this->postings->walletPayoutFailed($payout->id, $payout->user_id, $payout->amount_taka, $by->id)),
                    default => $this->returned($payout, $by),
                };
            }, 3);
        } catch (NegativeBalance) {
            throw new PaymentProblem('wallet_too_low');
        }
    }

    /**
     * One person of finance says no at once: the money never left the wallet, and the patient hears of it.
     *
     * @throws PaymentProblem nothing_waits, own_money (409)
     * @throws AuthorizationException
     */
    public function refuse(User $by, string $payoutId): void
    {
        Gate::forUser($by)->authorize(MoneyRights::OF_KIND[self::KIND]);
        DB::transaction(function () use ($by, $payoutId): void {
            $row = $this->locked($payoutId);
            $this->people->assertNotOwn($by, $row->user_id);
            $this->assertStands($row, 'pay');
            MoneyApproval::query()->where('kind', self::KIND)->where('subject_id', $row->id)->where('status', 'pending')->update(['status' => 'expired']);
            $this->end($row, 'refused', MoneyNotices::PAYOUT_REFUSED);
        }, 3);
    }

    /**
     * It was paid in the bank by hand.
     *
     * @param  string  $reference  what the bank calls it, 3 letters or more
     *
     * @throws PaymentProblem nothing_waits, own_money, payout_too_early (409)
     * @throws AuthorizationException
     */
    public function paid(User $by, string $payoutId, string $reference): void
    {
        Gate::forUser($by)->authorize(MoneyRights::OF_KIND[self::KIND]);
        DB::transaction(function () use ($by, $payoutId, $reference): void {
            $row = $this->locked($payoutId);
            $this->people->assertNotOwn($by, $row->user_id);
            $this->assertToPay($row);
            $row->reference = $reference;
            MoneyApproval::query()->where('kind', self::KIND)->where('subject_id', $row->id)->where('status', 'pending')->update(['status' => 'expired']);
            $this->end($row, 'paid', MoneyNotices::PAYOUT_PAID, $this->postings->walletPayoutSent($row->id, null, $row->amount_taka, $by->id));
        }, 3);
    }

    /**
     * The whole account number, for one payout, to somebody who pays it now. Who read it is written down with it.
     *
     * @return array{bank: string, branch: string, number: string}
     *
     * @throws PaymentProblem nothing_waits, own_money, payout_too_early (409)
     * @throws AuthorizationException
     */
    public function account(User $by, string $payoutId): array
    {
        Gate::forUser($by)->authorize(MoneyRights::OF_KIND[self::KIND]);

        return DB::transaction(function () use ($by, $payoutId): array {
            $row = $this->locked($payoutId);
            $this->people->assertNotOwn($by, $row->user_id);
            $this->assertToPay($row);
            $this->audit->audit('wallet_payout.account_read', $row, after: ['account_last4' => $row->account_last4]);

            return PayoutAccount::read($row->account_enc) ?? throw new PaymentProblem('nothing_waits');
        }, 3);
    }

    private function agree(WalletPayout $payout, User $by): void
    {
        $payout->forceFill(['status' => 'approved', 'agreed_entry_id' => $this->postings->walletPayoutAgreed($payout->id, $payout->user_id, $payout->amount_taka, $by->id)])->save();
        $this->audit->audit('wallet_payout.approved', $payout, ['status' => 'requested'], ['status' => $payout->status, 'amount_taka' => $payout->amount_taka]);
    }

    /** Paid, and days later it lies on our account again. */
    private function returned(WalletPayout $payout, User $by): void
    {
        $payout->forceFill(['returned_at' => $this->clock->now(),
            'return_entry_id' => $this->postings->walletPayoutReturned($payout->id, $payout->user_id, $payout->amount_taka, $by->id)])->save();
        $this->audit->audit('wallet_payout.returned', $payout, after: ['amount_taka' => $payout->amount_taka]);
        $this->tell($payout, MoneyNotices::PAYOUT_BACK);
    }

    private function end(WalletPayout $payout, string $status, string $notice, ?string $entryId = null): void
    {
        $before = $payout->status;
        $payout->forceFill(['status' => $status, 'ended_at' => $this->clock->now(), 'end_entry_id' => $entryId])->save();
        $this->audit->audit('wallet_payout.'.$status, $payout, ['status' => $before], ['status' => $status, 'amount_taka' => $payout->amount_taka]);
        $this->tell($payout, $notice);
    }

    private function tell(WalletPayout $payout, string $notice): void
    {
        [$userId, $id] = [$payout->user_id, $payout->id];
        DB::afterCommit(fn () => $this->notices->wallet($userId, $notice, $id));
    }

    /** @throws PaymentProblem nothing_waits (409) */
    private function assertStands(WalletPayout $row, string $what): void
    {
        if ($row->payment_id !== null || $row->status !== (self::ASKS[$what] ?? null) || $row->returned_at !== null) {
            throw new PaymentProblem('nothing_waits');
        }
    }

    /** @throws PaymentProblem nothing_waits, payout_too_early (409) */
    private function assertToPay(WalletPayout $row): void
    {
        $this->assertStands($row, 'failed');
        if ($row->pay_after === null || $row->pay_after->greaterThan($this->clock->now())) {
            throw new PaymentProblem('payout_too_early');
        }
    }

    private function locked(string $payoutId): WalletPayout
    {
        $userId = WalletPayout::query()->whereKey($payoutId)->value('user_id');
        $this->people->lockPayers([is_string($userId) ? $userId : throw new NotFoundHttpException]);

        return WalletPayout::query()->whereKey($payoutId)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
    }

    /** @return array{what: string, taka: int, last4: string|null} the yes counts for this and nothing else */
    private static function facts(WalletPayout $row, string $what): array
    {
        return ['what' => $what, 'taka' => $row->amount_taka, 'last4' => $row->account_last4];
    }
}
