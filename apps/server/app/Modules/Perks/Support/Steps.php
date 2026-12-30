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
        $shop = $this->shop($payerId, $purposeType);
        $loyalty = $this->loyalty($payerId, $purposeType);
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

    private function shop(string $payerId, string $purposeType): ?PerkTier
    {
        if (! $this->settings->bool('perks.enabled')) {
            return null;
        }
        $customer = BionicLink::query()->where('user_id', $payerId)->whereNull('unlinked_at')->first()?->customer;
        $tier = $customer === null || $customer->imported_at <= $this->clock->now()->subDays(self::SHOP_DAYS) ? null
            : PerkTier::query()->where('key', $customer->perk_tier_key)->where('is_active', true)->first();

        return $tier !== null && in_array($purposeType, $tier->applies_to, true) ? $tier : null;
    }

    private function loyalty(string $payerId, string $purposeType): ?LoyaltyTier
    {
        if (! $this->settings->bool('loyalty.enabled')) {
            return null;
        }
        $tier = LoyaltyStatus::query()->where('user_id', $payerId)->first()?->tier;
        $now = $this->clock->now();

        return $tier !== null && $tier->is_active && $tier->valid_from <= $now && ($tier->valid_to === null || $tier->valid_to > $now)
            && in_array($purposeType, $tier->applies_to, true) ? $tier : null;
    }

    private static function taka(int $listTaka, int $bp, ?int $mostTaka): int
    {
        return min($listTaka, Money::of($listTaka)->timesBasisPoints($bp)->taka, $mostTaka ?? PHP_INT_MAX);
    }
}
