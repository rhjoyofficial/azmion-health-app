<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\CouponRedemption;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a live 50 taka use of a fresh coupon on a fresh 500 taka booking checkout at the bank that carries the discount
 * (coupon_discount_taka 50, total 450), by the checkout's payer. Pass a checkout_id to use an existing checkout: its
 * coupon_discount_taka must already hold the redemptions' sum when the deferred check runs.
 *
 * @extends Factory<CouponRedemption>
 */
final class CouponRedemptionFactory extends Factory
{
    protected $model = CouponRedemption::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'coupon_id' => Coupon::factory(),
            'discount_taka' => 50,
            'checkout_id' => fn (array $attributes): string => (string) Checkout::factory()->create([
                'coupon_discount_taka' => $attributes['discount_taka'],
                'total_taka' => 500 - (int) $attributes['discount_taka'],
                'status' => 'awaiting_payment',
            ])->getKey(),
            'user_id' => fn (array $attributes) => Checkout::query()->whereKey($attributes['checkout_id'])->value('payer_user_id'),
            // Read just before the insert: the database refuses a time later than its clock (plan-WP-05 R19).
            'redeemed_at' => fn (): CarbonImmutable => CarbonImmutable::now(),
        ];
    }
}
