<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use App\Modules\Perks\Models\Coupon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an active fixed 50 taka coupon for bookings, valid from yesterday for 30 days, one use per user, no total
 * limit. percent() makes a percent coupon.
 *
 * @extends Factory<Coupon>
 */
final class CouponFactory extends Factory
{
    protected $model = Coupon::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => fn (): string => 'SAMPLE'.Str::upper(Str::random(8)),
            'kind' => 'fixed',
            'value_bp' => null,
            'value_taka' => 50,
            'max_discount_taka' => null,
            'min_spend_taka' => 0,
            'applies_to' => ['booking'],
            'valid_from' => CarbonImmutable::now()->subDay(),
            'valid_to' => CarbonImmutable::now()->addDays(30),
            'max_uses' => null,
            'max_uses_per_user' => 1,
            'is_active' => true,
            'created_by' => User::factory(),
        ];
    }

    public function percent(int $basisPoints): static
    {
        return $this->state(['kind' => 'percent', 'value_bp' => $basisPoints, 'value_taka' => null]);
    }
}
