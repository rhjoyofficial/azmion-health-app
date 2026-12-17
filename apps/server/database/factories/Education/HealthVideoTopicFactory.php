<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Modules\Education\Models\HealthVideoTopic;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an active sample topic with a unique `sample_` key (the sample marker of tables without is_sample).
 *
 * @extends Factory<HealthVideoTopic>
 */
final class HealthVideoTopicFactory extends Factory
{
    protected $model = HealthVideoTopic::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => 'sample_'.Str::lower(Str::random(10)),
            'name_en' => 'Healthy living',
            'name_bn' => 'সুস্থ জীবন',
            'sort' => 1,
            'is_active' => true,
        ];
    }
}
