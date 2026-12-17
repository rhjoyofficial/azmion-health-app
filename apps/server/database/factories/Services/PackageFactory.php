<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Services\Models\Package;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an active 1,500 taka sample package for 90 days with 3 GP consults and 10% off lab tests
 * (keys `_count` / `_bp`, plan-WP-05 R3).
 *
 * @extends Factory<Package>
 */
final class PackageFactory extends Factory
{
    protected $model = Package::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'sample_package_'.fake()->unique()->numerify('######'),
            'name_en' => 'Sample care package',
            'name_bn' => 'নমুনা প্যাকেজ',
            'price_taka' => 1500,
            'validity_days' => 90,
            'benefits' => ['gp_consult_count' => 3, 'lab_discount_bp' => 1000],
            'is_active' => true,
        ];
    }
}
