<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Modules\Perks\Models\PerkTier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an active sample tier giving 5% off bookings, at most 100 taka, with the second person who agreed to it.
 *
 * @extends Factory<PerkTier>
 */
final class PerkTierFactory extends Factory
{
    /** @use AgreedByTwo<PerkTier> */
    use AgreedByTwo;

    protected $model = PerkTier::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $number = fake()->unique()->numerify('#####');

        return [
            'key' => 'sample_tier_'.$number,
            'name_en' => 'Sample tier '.$number,
            'name_bn' => 'নমুনা স্তর '.$number,
            'discount_bp' => 500,
            'max_discount_taka' => 100,
            'applies_to' => ['booking'],
            'is_active' => true,
        ];
    }
}
