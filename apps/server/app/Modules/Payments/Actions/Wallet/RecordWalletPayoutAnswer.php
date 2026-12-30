<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\NotificationLink;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\WalletPayoutLock;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What became of wallet money that was sent to a card: the bank's word, or what two people read in its panel (plan-WP-13 decision 29). Only a
 * row on its way is changed, so the same word twice ends it once. One that is refused is not tried again: its money is in the wallet
 * again, and the next request sends it to an account.
 */
final class RecordWalletPayoutAnswer
{
    public function __construct(
        private readonly GatewayBinding $gateways,
        private readonly WalletPayoutLock $lock,
        private readonly Postings $postings,
        private readonly MoneyNotices $notices,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** The bank has taken the order. Nothing is booked: "taken" is not "arrived". */
    public function taken(string $payoutId, ?string $bankRef): void
    {
        $this->onItsWay($payoutId, static function (WalletPayout $payout) use ($bankRef): void {
            $payout->forceFill(['gateway_refund_ref' => $payout->gateway_refund_ref ?? $bankRef])->save();
        });
    }

    public function arrived(string $payoutId, ?User $by = null, ?string $note = null, ?string $bankRef = null): void
    {
        $this->onItsWay($payoutId, function (WalletPayout $payout, Payment $payment) use ($by, $note, $bankRef): void {
            $entryId = $this->postings->walletPayoutSent($payout->id, $this->gateways->for($payment->gateway)->clearingAccount(), $payout->amount_taka, $by?->id);
            $payout->gateway_refund_ref ??= $bankRef;
            $this->end($payout, 'paid', $entryId, MoneyNotices::PAYOUT_PAID, $by, $note);
        });
    }

    /** It surely did not arrive: the money is in the wallet again. */
    public function refused(string $payoutId, ?User $by = null, ?string $note = null): void
    {
        $this->onItsWay($payoutId, function (WalletPayout $payout) use ($by, $note): void {
            $entryId = $this->postings->walletPayoutFailed($payout->id, $payout->user_id, $payout->amount_taka, $by?->id);
            $this->end($payout, 'failed', $entryId, MoneyNotices::PAYOUT_BACK, $by, $note);
        });
    }

    /** No end yet: asked again tomorrow, never sent again. Finance sees it when it takes too long, a cancelled one at once. */
    public function notDecided(string $payoutId, ?string $bankRef = null, bool $isCancelled = false): void
    {
        $this->onItsWay($payoutId, function (WalletPayout $payout) use ($bankRef, $isCancelled): void {
            $now = $this->clock->now();
            $payout->forceFill(['checks' => $payout->checks + 1, 'next_check_at' => $now->addDay(), 'gateway_refund_ref' => $payout->gateway_refund_ref ?? $bankRef])->save();
            $sentAt = $payout->sent_at ?? throw new LogicException("wallet payout {$payout->id} does not say when it was sent");
            if (! $isCancelled && $sentAt->addDays($this->settings->int('refunds.on_its_way_days'))->greaterThan($now)) {
                return;
            }
            if (self::openQuestion($payout->id)->update(['last_seen_at' => $now]) === 0) {
                $found = MoneyDifference::query()->create(['kind' => DifferenceKind::RefundUnknown->value, 'wallet_payout_id' => $payout->id, 'payment_id' => $payout->payment_id,
                    'expected_paisa' => $payout->amount_taka * 100, 'found_paisa' => null, 'found_at' => $now, 'last_seen_at' => $now]);
                [$link, $id] = [new NotificationLink('payment', (string) $payout->payment_id), $found->id];
                DB::afterCommit(fn () => $this->notices->finance(MoneyRights::HAND_REFUND, MoneyNotices::FOR_FINANCE_REFUND_STUCK, $link, $id));
            }
        });
    }

    /**
     * The bank about a payout that two people have ended with "not arrived". Did it arrive after all, the same money may have left twice: finance
     * gets it as a difference with its sum. Nothing is booked, because nobody but them can say what became of the money in the wallet.
     *
     * @param  'done'|'refused'|'processing'|'cancelled'|'no_answer'  $said
     */
    public function late(string $payoutId, string $said): void
    {
        DB::transaction(function () use ($payoutId, $said): void {
            [$payout] = $this->lock->take($payoutId) ?? [null];
            if ($payout === null || $payout->status !== 'failed' || $payout->next_check_at === null || $payout->ended_at === null) {
                return;
            }
            $now = $this->clock->now();
            $isOver = in_array($said, ['done', 'refused'], true) || $payout->ended_at->addDays($this->settings->int('refunds.on_its_way_days'))->lessThanOrEqualTo($now);
            $payout->forceFill(['checks' => $payout->checks + 1, 'next_check_at' => $isOver ? null : $now->addDay()])->save();
            if ($said !== 'done') {
                return;
            }
            $found = MoneyDifference::query()->create(['kind' => DifferenceKind::RefundAmount->value, 'wallet_payout_id' => $payout->id, 'payment_id' => $payout->payment_id,
                'expected_paisa' => 0, 'found_paisa' => $payout->amount_taka * 100, 'found_at' => $now, 'last_seen_at' => $now]);
            $this->audit->audit('wallet_payout.arrived_late', $payout, after: ['amount_taka' => $payout->amount_taka]);
            [$link, $id] = [new NotificationLink('payment', (string) $payout->payment_id), $found->id];
            DB::afterCommit(fn () => $this->notices->finance(MoneyRights::HAND_REFUND, MoneyNotices::FOR_FINANCE_DIFFERENCE, $link, $id));
        }, 3);
    }

    /** @return Builder<MoneyDifference> "nobody knows how it ends", while that is open */
    public static function openQuestion(string $payoutId): Builder
    {
        return MoneyDifference::query()->where('wallet_payout_id', $payoutId)->where('kind', DifferenceKind::RefundUnknown->value)->where('status', 'open');
    }

    /** @param Closure(WalletPayout, Payment): void $write */
    private function onItsWay(string $payoutId, Closure $write): void
    {
        DB::transaction(function () use ($payoutId, $write): void {
            [$payout, $payment] = $this->lock->take($payoutId) ?? [null, null];
            if ($payout !== null && $payment !== null && $payout->status === 'initiated') {
                $write($payout, $payment);
            }
        }, 3);
    }

    private function end(WalletPayout $payout, string $status, string $entryId, string $notice, ?User $by, ?string $note): void
    {
        $now = $this->clock->now();
        // Two people can be wrong about "not arrived": the bank is asked for some days more (late()).
        $payout->forceFill(['status' => $status, 'ended_at' => $now, 'next_check_at' => $status === 'failed' && $by !== null ? $now->addDay() : null, 'end_entry_id' => $entryId])->save();
        $this->audit->audit('wallet_payout.'.$status, $payout, ['status' => 'initiated'], ['status' => $status, 'amount_taka' => $payout->amount_taka]);
        self::openQuestion($payout->id)->update($by === null ? ['status' => 'gone', 'solved_at' => $now] : ['status' => 'solved', 'solved_by' => $by->id, 'solved_at' => $now, 'note' => $note]);
        MoneyApproval::query()->where('kind', TellPanel::KIND)->where('subject_id', $payout->id)->where('status', 'pending')->update(['status' => 'expired']);
        [$userId, $id] = [$payout->user_id, $payout->id];
        DB::afterCommit(fn () => $this->notices->wallet($userId, $notice, $id));
    }
}
