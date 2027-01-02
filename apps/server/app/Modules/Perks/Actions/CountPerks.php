<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Payments\Contracts\KeptMoney;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Support\EarnRules;
use App\Modules\Perks\Support\TokenPurse;
use Illuminate\Support\Facades\DB;

/**
 * One finished consult counts (plan-WP-14 decision 6): its days are over, nothing is owed back on the booking, and no complaint is open. The
 * payer gets tokens for the money we kept, and the loyalty step is counted again. Nothing is ever taken back later, so nobody stands below zero.
 *
 * Lock order: the booking (5), the basket (9), the row (13b), the loyalty of the login (13e), the token book (15).
 */
final readonly class CountPerks
{
    public function __construct(
        private BookingDebts $bookings,
        private EarningHolds $holds,
        private EarnRules $rules,
        private TokenPurse $purse,
        private RecountLoyalty $loyalty,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /** @return string|null the login that got tokens; null: none, or the row waits another day */
    public function handle(string $creditId): ?string
    {
        $basketId = PerkCredit::query()->findOrFail($creditId)->checkout_id;
        $bookingId = (string) KeptMoney::of([$basketId])[$basketId]->bookingId;

        return DB::transaction(function () use ($creditId, $basketId, $bookingId): ?string {
            $debt = $this->bookings->lock($bookingId);
            $isFinal = $debt !== null && ($debt->refundBp === null || $debt->isSettled) && ! $this->holds->of($bookingId);
            $taka = KeptMoney::lock([$basketId])[$basketId]->taka;
            // Written only while it waits: a counted row is never written again, and another worker may have been quicker.
            $isMine = DB::update("UPDATE perk_credits SET updated_at = updated_at WHERE id = ? AND state = 'waiting'", [$creditId]) === 1;
            $credit = PerkCredit::query()->findOrFail($creditId);
            $now = $this->clock->now();
            if (! $isMine || $credit->ready_at > $now) {
                return null;
            }
            if (! $isFinal) {
                // Asked again tomorrow. Nobody is told why: the payer may be somebody else than the patient who complained.
                $credit->forceFill(['ready_at' => $now->addDay()])->save();

                return null;
            }

            return $this->count($credit, $bookingId, $taka);
        }, 3);
    }

    private function count(PerkCredit $credit, string $bookingId, int $taka): ?string
    {
        if ($taka === 0) {
            $credit->forceFill(['state' => 'dropped'])->save();
            $this->audit->audit('perk_credit.dropped', $credit, ['state' => 'waiting'], ['state' => 'dropped']);

            return null;
        }
        $rule = $this->rules->find($bookingId, $taka, $credit->consult_ended_at);
        $credit->forceFill(['state' => 'counted', 'base_taka' => $taka, 'tokens' => $this->rules->tokens($rule, $taka), 'earn_rule_id' => $rule?->id, 'counted_at' => $this->clock->now()])->save();
        $this->loyalty->handle($credit->user_id);
        $this->purse->earn($credit);
        $this->audit->audit('perk_credit.counted', $credit, ['state' => 'waiting'], $credit->only(['state', 'base_taka', 'tokens', 'earn_rule_id']));

        return $credit->tokens > 0 ? $credit->user_id : null;
    }
}
