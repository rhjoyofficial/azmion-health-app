<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Booking\Contracts\HeldMoney;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\UnusedReason;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the bank called risky and nobody has decided yet (plan-WP-13 decision 15). Another amount or currency than ours is not in here: that
 * money can never buy anything, so the thing may be paid in the right way meanwhile.
 */
final class MoneyBeingChecked implements HeldMoney
{
    public function __construct(private readonly SettingsService $settings) {}

    public function until(array $bookingIds): array
    {
        return $this->untilOf('booking', $bookingIds);
    }

    /**
     * @param  array<int, string>  $purposeIds
     * @return array<string, CarbonImmutable> by what it is for: when RefuseOldHeldPaymentsJob sends it back, if nobody decides before
     */
    public function untilOf(string $purposeType, array $purposeIds): array
    {
        if ($purposeIds === []) {
            return [];
        }
        $hours = $this->settings->int('payments.held_hours');

        return DB::table('payments as p')->join('checkouts as c', 'c.id', '=', 'p.checkout_id')
            ->where('c.purpose_type', $purposeType)->whereIn('c.purpose_id', $purposeIds)
            ->where('p.status', PaymentStatus::OnHold->value)->where('p.hold_reason', HoldReason::Risk->value)
            ->groupBy('c.purpose_id')->selectRaw('c.purpose_id, max(p.validated_at) AS since')->pluck('since', 'purpose_id')
            ->map(static fn (string $since): CarbonImmutable => CarbonImmutable::parse($since)->utc()->addHours($hours))->all();
    }

    /**
     * Did money come for it that can not buy it: another amount or currency, or risky and refused? It goes back without the payer, and
     * whoever is asked to pay then is told that this is a new payment.
     */
    public function firstGoesBack(string $purposeType, string $purposeId): bool
    {
        return DB::table('payments as p')->join('checkouts as c', 'c.id', '=', 'p.checkout_id')
            ->where('c.purpose_type', $purposeType)->where('c.purpose_id', $purposeId)
            ->where(static fn ($query) => $query->where('p.unused_reason', UnusedReason::HeldRefused->value)
                ->orWhere(static fn ($held) => $held->where('p.status', PaymentStatus::OnHold->value)->where('p.hold_reason', '!=', HoldReason::Risk->value)))
            ->exists();
    }
}
