<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Modules\Perks\Models\LoyaltyTier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an active sample tier: 5% off bookings, at most 100 taka, reached by a spend over the window,
 * with the second person who agreed to it.
 *
 * @extends Factory<LoyaltyTier>
 */
final class LoyaltyTierFactory extends Factory
{
    /** @use AgreedByTwo<LoyaltyTier> */
    use AgreedByTwo;

    protected $model = LoyaltyTier::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1000, 9_999_999);

        return [
            'key' => 'sample_loyalty_'.$number,
            'name_en' => 'Sample loyalty '.$number,
            'name_bn' => 'নমুনা আনুগত্য '.$number,
            'measure' => 'spend_taka',
            'threshold' => $number,
            'discount_bp' => 500,
            'max_discount_taka' => 100,
            'applies_to' => ['booking'],
            'sort' => 1,
            'valid_from' => CarbonImmutable::now()->subDay(),
            'valid_to' => null,
            'is_active' => true,
        ];
    }
}
