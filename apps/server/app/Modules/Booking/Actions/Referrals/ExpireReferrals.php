<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Referrals;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\ReferralState;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\ReferralStates;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ends the referrals nobody answered or booked in their days (plan-WP-12 decision 43). The pages and the Actions count the last day by
 * themselves (ReferralStates); this only makes the row say so. One whose booking still waits for its payment is left for the next look.
 */
final class ExpireReferrals
{
    /** So many one look goes through; the next one comes in an hour. */
    private const int AT_ONCE = 500;

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly ConsultFacts $consults,
        private readonly ReferralStates $states,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return int how many ended */
    public function handle(): int
    {
        $due = Referral::query()->whereRaw(ReferralStatus::OPEN_SQL)->where('expires_at', '<=', $this->clock->now())
            ->orderBy('expires_at')->limit(self::AT_ONCE)->get(['id']);
        $ended = 0;
        foreach ($due as $one) {
            try {
                $ended += (int) $this->one($one->id);
            } catch (Throwable $fault) {
                // One that fails does not keep the others.
                report($fault);
            }
        }

        return $ended;
    }

    /** One of them, in its own transaction, the person first. True: it ended now. */
    public function one(string $referralId): bool
    {
        return DB::transaction(function () use ($referralId): bool {
            $consultId = Referral::query()->whereKey($referralId)->value('from_consult_id');
            $personId = $this->consults->byId(is_string($consultId) ? $consultId : '')['personId'] ?? null;
            if ($personId === null) {
                return false;
            }
            $this->guard->hold($personId);

            return $this->end(Referral::query()->whereKey($referralId)->lockForUpdate()->firstOrFail());
        }, 3);
    }

    /** Under the locks of the person and of this row: ends it when its days are over and the row does not say so yet. */
    public function end(Referral $referral): bool
    {
        if ($this->states->of($referral) !== ReferralState::Expired || $referral->status === ReferralStatus::Expired->value) {
            return false;
        }
        $before = $referral->status;
        $referral->forceFill(['status' => ReferralStatus::Expired->value])->save();
        $this->audit->audit('referral.expired', $referral, ['status' => $before], ['status' => $referral->status]);

        return true;
    }
}
