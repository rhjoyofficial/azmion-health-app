<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Jobs\SendRefundJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\RefundQueue;
use App\Modules\Payments\Support\TwoPeople;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Another way for a refund that is decided and not on its way (plan-WP-13 decisions 23 and 25).
 *
 * - The payer takes the wallet instead of the card, until it is sent.
 * - Finance, when our own tries are over: send it again, or put it into the wallet with the patient's yes written down.
 *
 * Each of them asks the bank about the earlier numbers first, before a row is held (AskBeforeItLeaves), and looks at the row again under the lock.
 */
final class RetryRefund
{
    public function __construct(
        private readonly Baskets $baskets,
        private readonly BookablePerson $bookable,
        private readonly OpenRefund $refunds,
        private readonly RefundQueue $queue,
        private readonly TwoPeople $people,
        private readonly AskBeforeItLeaves $ask,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws PaymentProblem own_money, refund_not_parked, bank_says_arrived, bank_still_working, bank_gives_no_answer (409)
     * @throws AuthorizationException
     */
    public function again(User $by, string $refundId): void
    {
        Gate::forUser($by)->authorize(MoneyRights::HAND_REFUND);
        $this->ask->orRefuse($this->parked($by, $refundId));
        DB::transaction(function () use ($by, $refundId): void {
            $refund = $this->parked($by, $refundId, isLocked: true);
            $refund->forceFill(['next_check_at' => $this->clock->now()])->save();
            $this->audit->audit('refund.again', $refund, after: ['next_check_at' => $refund->next_check_at]);
            DB::afterCommit(static fn () => SendRefundJob::dispatch($refundId));
        }, 3);
    }

    /**
     * @param  string  $note  how the patient said yes, 10 letters or more
     *
     * @throws PaymentProblem own_money, refund_not_parked, bank_says_arrived, bank_still_working, bank_gives_no_answer (409)
     * @throws AuthorizationException
     */
    public function intoWallet(User $by, string $refundId, string $note): Refund
    {
        Gate::forUser($by)->authorize(MoneyRights::HAND_REFUND);
        $this->ask->orRefuse($this->parked($by, $refundId));

        return DB::transaction(function () use ($by, $refundId, $note): Refund {
            $new = $this->refunds->follow($this->parked($by, $refundId, isLocked: true), intoWallet: true, note: $note);
            TellPanel::isOver($refundId);
            $this->audit->audit('refund.into_wallet', $new, after: ['wallet_taka' => $new->wallet_taka]);

            return $new;
        }, 3);
    }

    /**
     * A second press gets the refund of the first one: it is in the wallet, as was asked.
     *
     * @throws PaymentProblem refund_sent (409): it is on its way or done; bank_checks_refund, bank_says_arrived (409)
     * @throws NotFoundHttpException not the payer, or this refund goes to the card in any case
     */
    public function intoWalletByPayer(User $payer, string $refundId): Refund
    {
        $seen = $this->ofPayer($payer, $refundId) ?? throw new NotFoundHttpException;
        if ($seen->status === RefundStatus::Approved->value && $this->isOfChoice($seen)) {
            $this->ask->orRefuse($seen, isPayer: true);
        }

        return DB::transaction(function () use ($payer, $refundId): Refund {
            $seen = $this->ofPayer($payer, $refundId) ?? throw new NotFoundHttpException;
            $refund = $this->locked($seen);
            $done = Refund::query()->where('retry_of_id', $refund->id)->where('destination', 'wallet')->first();
            if ($done !== null) {
                return $done;
            }
            if (! $this->isOfChoice($refund)) {
                throw new NotFoundHttpException;
            }
            if ($refund->status !== RefundStatus::Approved->value) {
                throw new PaymentProblem('refund_sent');
            }

            return $this->refunds->follow($refund, intoWallet: true);
        }, 3);
    }

    /** Is the wallet offered to this login now? The press asks again. */
    public function mayTakeWallet(User $payer, Refund $refund): bool
    {
        return $refund->status === RefundStatus::Approved->value && $this->isOfChoice($refund) && $this->ofPayer($payer, $refund->id) !== null;
    }

    /** Until when the page may say "into my wallet instead": then it is sent. */
    public function sentAt(Refund $refund): ?CarbonImmutable
    {
        return $this->queue->leavesAt($refund);
    }

    /**
     * Money that bought nothing goes back whole to its card; who may not be booked for any more has no use for a wallet; and a setting may
     * take the choice away (decision 23).
     */
    private function isOfChoice(Refund $refund): bool
    {
        return $refund->cash_taka > 0 && $refund->retry_of_id === null && $this->settings->enum('refunds.destination') !== 'original_method'
            && ! Payment::query()->whereKey($refund->payment_id)->where('late_after_hold', true)->exists()
            && $this->bookable->is(Checkout::query()->findOrFail($refund->checkout_id)->person_id);
    }

    private function ofPayer(User $payer, string $refundId): ?Refund
    {
        return Refund::query()->whereKey($refundId)->whereHas('checkout', static fn ($basket) => $basket->where('payer_user_id', $payer->id))->first();
    }

    /** Read once before the bank is asked, and once more under the lock: whoever was faster has given it a day, an end or a follower. */
    private function parked(User $by, string $refundId, bool $isLocked = false): Refund
    {
        $seen = Refund::query()->findOr($refundId, static fn () => throw new NotFoundHttpException);
        $basket = Checkout::query()->findOrFail($seen->checkout_id);
        $refund = $isLocked ? $this->locked($seen) : $seen;
        $this->people->assertNotOwn($by, $basket->payer_user_id, $basket->person_id);

        return RefundQueue::isParked($refund) && Refund::query()->where('retry_of_id', $refund->id)->doesntExist() ? $refund : throw new PaymentProblem('refund_not_parked');
    }

    private function locked(Refund $seen): Refund
    {
        $this->baskets->lock([$seen->checkout_id]);
        $this->baskets->lockPayments([$seen->checkout_id]);

        return $this->baskets->lockRefunds([$seen->checkout_id])->get($seen->id) ?? throw new NotFoundHttpException;
    }
}
