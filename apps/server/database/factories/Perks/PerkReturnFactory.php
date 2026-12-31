<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\CouponRedemption;
use App\Modules\Perks\Models\PerkReturn;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: 10 taka of the 50 taka coupon of a fresh paid basket came back by the rule. No tokens: those need a lot in the same transaction.
 *
 * @extends Factory<PerkReturn>
 */
final class PerkReturnFactory extends Factory
{
    protected $model = PerkReturn::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'checkout_id' => function (): string {
                $use = CouponRedemption::factory()->create(['coupon_id' => Coupon::factory()]);
                Checkout::query()->whereKey($use->checkout_id)->update(['status' => 'paid', 'money_paid_taka' => 450]);

                return (string) $use->checkout_id;
            },
            'kind' => 'rule',
            'cause_ref' => fn (): string => (string) Str::uuid7(),
            'coupon_taka' => 10,
        ];
    }
}
