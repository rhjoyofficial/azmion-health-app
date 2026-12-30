<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\NotificationLink;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentState;
use App\Modules\Payments\Support\Postings;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes down what became of a refund that was sent (plan-WP-13 decisions 24 and 25): the bank's word, or what two people read in its panel.
 * One transaction under the locks of the plan (9, 11, 12, 15). Only a row that is on its way is changed, so the same word twice, or two
 * words that cross, end it once.
 */
final class RecordRefundAnswer
{
    public function __construct(
        private readonly GatewayBinding $gateways,
        private readonly Baskets $baskets,
        private readonly Postings $postings,
        private readonly PaymentState $payments,
        private readonly OpenRefund $refunds,
        private readonly MoneyNotices $notices,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** The bank has taken the order. Nothing is booked: "taken" is not "arrived". */
    public function taken(string $refundId, ?string $bankRef): void
    {
        $this->onItsWay($refundId, static function (Refund $refund) use ($bankRef): void {
            $refund->forceFill(['gateway_refund_ref' => $refund->gateway_refund_ref ?? $bankRef])->save();
        });
    }

    /** The money is with the patient (P7). $by and $note: a person read it in the panel, and a second one agreed. */
    public function arrived(string $refundId, ?User $by = null, ?string $note = null, ?string $bankRef = null): void
    {
        $this->reached($refundId, $by, $note, static fn (Refund $refund): ?string => $refund->gateway_refund_ref ?? $bankRef);
    }

    /**
     * The money is with the patient, under the number of an earlier try. That number stands on the row from now on, so the line of the bank
     * finds it; if this try is paid as well, its own line finds nothing and stands in the list of differences.
     */
    public function arrivedEarlier(string $refundId, string $bankRef): void
    {
        $this->reached($refundId, null, null, function (Refund $refund) use ($bankRef): string {
            $this->audit->audit('refund.arrived_earlier', $refund, ['gateway_refund_ref' => $refund->gateway_refund_ref], ['gateway_refund_ref' => $bankRef]);

            return $bankRef;
        });
    }

    /** @param Closure(Refund): (string|null) $bankRef */
    private function reached(string $refundId, ?User $by, ?string $note, Closure $bankRef): void
    {
        $this->onItsWay($refundId, function (Refund $refund, Payment $payment) use ($refundId, $by, $note, $bankRef): void {
            $entryId = $this->postings->refundSent($refund->id, $this->gateways->for($payment->gateway)->clearingAccount(), $refund->to_send_taka);
            $refund->forceFill(['to_send_taka' => 0, 'next_check_at' => null, 'completed_at' => $this->clock->now(), 'journal_entry_id' => $entryId,
                'gateway_refund_ref' => $bankRef($refund)]);
            $this->end($refund, RefundStatus::Succeeded, $by, $note);
            $back = (int) Refund::query()->where('payment_id', $payment->id)->where('status', RefundStatus::Succeeded->value)->sum('cash_taka');
            $now = $back === $payment->amount_taka ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded;
            if ($payment->status !== $now->value) {
                $this->payments->change($payment, $now);
            }
            DB::afterCommit(static fn () => RefundDone::dispatch($refundId));
        });
    }

    /**
     * It surely did not reach the patient, so it gets a follower in the same transaction: the debt is never without a row. The first ones
     * leave by themselves, a day apart. After `refunds.retry_count` tries the follower is parked and finance decides (RefundQueue).
     */
    public function refused(string $refundId, ?User $by = null, ?string $note = null): void
    {
        $this->onItsWay($refundId, function (Refund $refund) use ($by, $note): void {
            $refund->forceFill(['to_send_taka' => 0, 'next_check_at' => null]);
            $this->end($refund, RefundStatus::Failed, $by, $note);
            $next = $this->refunds->follow($refund, intoWallet: false);
            // The row of the first try and its followers share cause and basket.
            $tries = Refund::query()->where('checkout_id', $refund->checkout_id)->where('reason_code', $refund->reason_code)->where('cause_ref', $refund->cause_ref)
                ->where('status', RefundStatus::Failed->value)->count();
            if ($tries < $this->settings->int('refunds.retry_count')) {
                $next->forceFill(['next_check_at' => $this->clock->now()->addDay()])->save();
            } else {
                $this->tellFinance($refund, $refund->id);
            }
            if ($refund->retry_of_id === null) {
                [$basketId, $first] = [$refund->checkout_id, $refund->id];
                DB::afterCommit(fn () => $this->notices->payer($basketId, MoneyNotices::REFUND_DELAYED, $first));
            }
        });
    }

    /**
     * No end yet: still on its way, no answer, or cancelled. It is asked again tomorrow and never sent again. Finance sees it when it takes
     * too long; a cancelled one at once, because the bank does not say whether the patient has the money.
     */
    public function notDecided(string $refundId, ?string $bankRef = null, bool $isCancelled = false): void
    {
        $this->onItsWay($refundId, function (Refund $refund) use ($bankRef, $isCancelled): void {
            $now = $this->clock->now();
            $refund->forceFill(['checks' => $refund->checks + 1, 'next_check_at' => $now->addDay(), 'gateway_refund_ref' => $refund->gateway_refund_ref ?? $bankRef])->save();
            $sentAt = CarbonImmutable::parse((string) ($refund->rule_snapshot['sent_at'] ?? throw new LogicException("refund {$refund->id} does not say when it was sent")));
            if (! $isCancelled && $sentAt->addDays($this->settings->int('refunds.on_its_way_days'))->greaterThan($now)) {
                return;
            }
            $open = MoneyDifference::query()->where('refund_id', $refund->id)->where('kind', DifferenceKind::RefundUnknown->value)->where('status', 'open');
            if ($open->update(['last_seen_at' => $now]) === 0) {
                $found = MoneyDifference::query()->create(['kind' => DifferenceKind::RefundUnknown->value, 'refund_id' => $refund->id, 'payment_id' => $refund->payment_id,
                    'expected_paisa' => $refund->to_send_taka * 100, 'found_paisa' => null, 'found_at' => $now, 'last_seen_at' => $now]);
                $this->tellFinance($refund, $found->id);
            }
        });
    }

    /** Not sent, because an earlier try is on its way after all. It is looked at again tomorrow, and finance hears of it once. */
    public function waitsForEarlier(string $refundId): void
    {
        DB::transaction(function () use ($refundId): void {
            $basketId = (string) Refund::query()->whereKey($refundId)->value('checkout_id');
            $this->baskets->lock([$basketId]);
            $this->baskets->lockPayments([$basketId]);
            $refund = $this->baskets->lockRefunds([$basketId])->get($refundId);
            if ($refund?->status === RefundStatus::Approved->value) {
                $refund->forceFill(['next_check_at' => $this->clock->now()->addDay()])->save();
                $this->tellFinance($refund, $refund->id);
            }
        }, 3);
    }

    /** @param Closure(Refund, Payment): void $write */
    private function onItsWay(string $refundId, Closure $write): void
    {
        DB::transaction(function () use ($refundId, $write): void {
            $basketId = (string) Refund::query()->whereKey($refundId)->value('checkout_id');
            $this->baskets->lock([$basketId]);
            $payments = $this->baskets->lockPayments([$basketId]);
            $refund = $this->baskets->lockRefunds([$basketId])->get($refundId);
            if ($refund !== null && $refund->status === RefundStatus::Initiated->value) {
                $write($refund, $payments->get((string) $refund->payment_id) ?? throw new LogicException("refund {$refund->id} has no payment"));
            }
        }, 3);
    }

    /** The row has its end: nobody asks, looks or agrees about it any more. */
    private function end(Refund $refund, RefundStatus $status, ?User $by, ?string $note): void
    {
        $refund->forceFill(['status' => $status->value])->save();
        $this->audit->audit('refund.'.$status->value, $refund, ['status' => RefundStatus::Initiated->value], ['status' => $status->value, 'cash_taka' => $refund->cash_taka]);
        MoneyDifference::query()->where('refund_id', $refund->id)->where('kind', DifferenceKind::RefundUnknown->value)->where('status', 'open')
            ->update($by === null ? ['status' => 'gone'] : ['status' => 'solved', 'solved_by' => $by->id, 'solved_at' => $this->clock->now(), 'note' => $note]);
        MoneyApproval::query()->where('kind', TellPanel::KIND)->where('subject_id', $refund->id)->where('status', 'pending')->update(['status' => 'expired']);
    }

    /** @param string $event the refund that failed, or the difference that was opened: a refund can come back to finance after somebody closed it */
    private function tellFinance(Refund $refund, string $event): void
    {
        $link = new NotificationLink('payment', (string) $refund->payment_id);
        DB::afterCommit(fn () => $this->notices->finance(MoneyRights::HAND_REFUND, MoneyNotices::FOR_FINANCE_REFUND_STUCK, $link, $event));
    }
}
