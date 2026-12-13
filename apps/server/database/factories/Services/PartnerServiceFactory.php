<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an active 300 taka lab test of a fresh partner.
 *
 * @extends Factory<PartnerService>
 */
final class PartnerServiceFactory extends Factory
{
    protected $model = PartnerService::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'partner_id' => Partner::factory(),
            'kind' => 'lab_test',
            'code' => 'SAMPLE-'.fake()->unique()->numerify('######'),
            'name_en' => 'Sample blood test',
            'name_bn' => 'নমুনা রক্ত পরীক্ষা',
            'price_taka' => 300,
            'is_active' => true,
        ];
    }
}
