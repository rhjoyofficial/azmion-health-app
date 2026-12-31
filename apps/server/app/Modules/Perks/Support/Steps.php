<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Money\Money;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\Discount;
use App\Modules\Perks\Models\BionicLink;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkTier;

/** The discounts that come by themselves: the step in the Bionic shop and the loyalty step. The better one counts, both only with `loyalty.stack_with_perk`. */
final readonly class Steps
{
    /** The shop is silent: its last word counts so long (plan-WP-14 decision 10). */
    private const int SHOP_DAYS = 30;

    public function __construct(private SettingsService $settings, private Clock $clock) {}

    public function of(string $payerId, string $purposeType, int $listTaka): Discount
    {
        $shop = self::forThis($this->shop($payerId), $purposeType);
        $loyalty = self::forThis($this->loyalty($payerId), $purposeType);
        $shopTaka = $shop === null ? 0 : self::taka($listTaka, $shop->discount_bp, $shop->max_discount_taka);
        $loyaltyTaka = $loyalty === null ? 0 : self::taka($listTaka, $loyalty->discount_bp, $loyalty->max_discount_taka);
        if ($this->settings->bool('loyalty.stack_with_perk')) {
            $loyaltyTaka = min($loyaltyTaka, $listTaka - $shopTaka);
        } elseif ($shopTaka >= $loyaltyTaka) {
            $loyaltyTaka = 0;
        } else {
            $shopTaka = 0;
        }

        return new Discount(perkTaka: $shopTaka, perkTierId: $shopTaka === 0 ? null : $shop->id, loyaltyTaka: $loyaltyTaka, loyaltyTierId: $loyaltyTaka === 0 ? null : $loyalty?->id);
    }

    /** The tier that counts now for this login, whatever is bought. */
    public function shop(string $payerId): ?PerkTier
    {
        if (! $this->settings->bool('perks.enabled')) {
            return null;
        }
        $customer = BionicLink::query()->where('user_id', $payerId)->whereNull('unlinked_at')->first()?->customer;

        return $customer === null || $customer->imported_at <= $this->clock->now()->subDays(self::SHOP_DAYS) ? null
            : PerkTier::query()->where('key', $customer->perk_tier_key)->where('is_active', true)->first();
    }

    /** The step that counts now for this login, whatever is bought. */
    public function loyalty(string $payerId): ?LoyaltyTier
    {
        if (! $this->settings->bool('loyalty.enabled')) {
            return null;
        }
        $tier = LoyaltyStatus::query()->where('user_id', $payerId)->first()?->tier;
        $now = $this->clock->now();

        return $tier !== null && $tier->is_active && $tier->valid_from <= $now && ($tier->valid_to === null || $tier->valid_to > $now) ? $tier : null;
    }

    /**
     * @template TStep of LoyaltyTier|PerkTier
     *
     * @param  TStep|null  $step
     * @return TStep|null
     */
    private static function forThis(LoyaltyTier|PerkTier|null $step, string $purposeType): LoyaltyTier|PerkTier|null
    {
        return $step !== null && in_array($purposeType, $step->applies_to, true) ? $step : null;
    }

    private static function taka(int $listTaka, int $bp, ?int $mostTaka): int
    {
        return min($listTaka, Money::of($listTaka)->timesBasisPoints($bp)->taka, $mostTaka ?? PHP_INT_MAX);
    }
}
