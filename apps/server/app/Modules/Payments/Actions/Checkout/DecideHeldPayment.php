<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Checkout;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Purposes;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A held payment is let through or sent back (plan-WP-13 decision 15). SettlePayment moves the money; here is asked who may.
 *
 * - Let through: only a risky one. Above the sum of one person it needs a second.
 * - Sent back: one person, whatever the sum. Only when a part cannot go back by itself (paisa, another currency) somebody gives it back by
 *   hand in the panel of the bank, and a second person looks at that.
 * - Nobody decides a risky one for `payments.held_hours`: the clock sends it back. The others have no clock:
 *   finance is told once more after the same hours (TellLateHeldMoney).
 */
final class DecideHeldPayment
{
    /** `money_approvals.kind` */
    public const string KIND = 'held_payment';

    public function __construct(
        private readonly SettlePayment $settle,
        private readonly Purposes $purposes,
        private readonly Baskets $baskets,
        private readonly TwoPeople $people,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $note  why, 10 letters or more
     * @return bool it is done; false: it waits for a second person
     *
     * @throws PaymentProblem nothing_waits, own_money, not_released, waits_already (409)
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     */
    public function release(User $by, string $paymentId, string $note): bool
    {
        return $this->byPerson($by, $paymentId, true, $note);
    }

    /**
     * @param  string  $note  why, 10 letters or more
     * @return bool it is done; false: it waits for a second person
     *
     * @throws PaymentProblem nothing_waits, own_money, waits_already (409)
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     */
    public function refuse(User $by, string $paymentId, string $note): bool
    {
        return $this->byPerson($by, $paymentId, false, $note);
    }

    /**
     * The second person answers.
     *
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            [$payment, $basket] = $this->locked($asked->subject_id);
            $row = $this->people->decide($asked->id, $by, $agrees, $basket->person_id);
            if (! $agrees) {
                return;
            }
            $lets = (bool) ($row->payload['release'] ?? throw new PaymentProblem('nothing_waits'));
            if ($payment->status !== PaymentStatus::OnHold->value || TwoPeople::hash($row->payload) !== TwoPeople::hash($this->facts($payment, $lets))) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->do($payment, $lets, $by, $row->reason);
        }, 3);
    }

    /** Nobody decided in time. Does nothing when somebody did, or when it is not a risky one. */
    public function refuseByClock(string $paymentId): void
    {
        DB::transaction(function () use ($paymentId): void {
            [$payment] = $this->locked($paymentId);
            $isOver = $payment->validated_at?->addHours($this->settings->int('payments.held_hours'))->lessThanOrEqualTo($this->clock->now()) === true;
            if ($payment->status === PaymentStatus::OnHold->value && $payment->hold_reason === HoldReason::Risk->value && $isOver) {
                $this->do($payment, false, null, null);
            }
        }, 3);
    }

    private function byPerson(User $by, string $paymentId, bool $lets, string $note): bool
    {
        Gate::forUser($by)->authorize(MoneyRights::OF_KIND[self::KIND]);

        return DB::transaction(function () use ($by, $paymentId, $lets, $note): bool {
            [$payment, $basket] = $this->locked($paymentId);
            $this->people->assertNotOwn($by, $basket->payer_user_id, $basket->person_id);
            if ($payment->status !== PaymentStatus::OnHold->value) {
                throw new PaymentProblem('nothing_waits');
            }
            if ($lets && $payment->hold_reason !== HoldReason::Risk->value) {
                throw new PaymentProblem('not_released');
            }
            if ($lets ? $payment->amount_taka > $this->people->threshold() : self::leavesARest($payment)) {
                $this->people->ask(self::KIND, $payment->id, $payment->amount_taka, $by, $note, $basket->payer_user_id, $basket->person_id, $this->facts($payment, $lets));

                return false;
            }
            $this->do($payment, $lets, $by, $note);

            return true;
        }, 3);
    }

    /** A part of the money cannot go back by itself: paisa, or another currency than ours. */
    public static function leavesARest(Payment $payment): bool
    {
        return $payment->hold_reason === HoldReason::Currency->value || ($payment->hold_reason === HoldReason::Amount->value && ($payment->confirmed_paisa ?? 0) % 100 !== 0);
    }

    /** @param User|null $by null: the clock */
    private function do(Payment $payment, bool $lets, ?User $by, ?string $note): void
    {
        $this->audit->audit($lets ? 'payment.release_decided' : 'payment.refuse_decided', $payment, after: ['amount_taka' => $payment->amount_taka, 'by_clock' => $by === null]);
        if ($by !== null) {
            // Here and not in the audit log: from here it can go with the account of the payer.
            $payment->forceFill(['hold_note' => $note])->save();
        }
        $lets ? $this->settle->release($payment->id) : $this->settle->refuse($payment->id);
        // It is decided: what still waits for a second person has nothing to decide any more.
        MoneyApproval::query()->where('kind', self::KIND)->where('subject_id', $payment->id)->where('status', 'pending')->update(['status' => 'expired']);
        if ($by !== null) {
            MoneyDifference::query()->where('payment_id', $payment->id)->where('kind', DifferenceKind::Amount->value)->where('status', 'open')
                ->update(['status' => 'solved', 'solved_by' => $by->id, 'solved_at' => $this->clock->now(), 'note' => $note]);
        }
    }

    /**
     * The locks of SettlePayment, in its order: it takes them again inside.
     *
     * @return array{0: Payment, 1: Checkout}
     */
    private function locked(string $paymentId): array
    {
        $seen = Checkout::query()->whereHas('payments', static fn ($query) => $query->whereKey($paymentId))->first() ?? throw new NotFoundHttpException;
        $this->purposes->of($seen->purpose_type)->lock($seen->purpose_id);
        $baskets = $this->baskets->lockFor($seen->purpose_type, $seen->purpose_id);
        $this->baskets->lockDuesIn($baskets->modelKeys());
        $payment = $this->baskets->lockPayments($baskets->modelKeys())->get($paymentId) ?? throw new NotFoundHttpException;

        return [$payment, $baskets->get($payment->checkout_id) ?? $seen];
    }

    /** @return array{release: bool, taka: int, paisa: int|null} the yes of the second person counts for this and nothing else */
    private function facts(Payment $payment, bool $lets): array
    {
        return ['release' => $lets, 'taka' => $payment->amount_taka, 'paisa' => $payment->confirmed_paisa];
    }
}
