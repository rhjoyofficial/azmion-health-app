<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Modules\Education\Models\HealthVideoTopic;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an active sample topic with a unique `sample_` key (the sample marker of tables without is_sample) and unique names.
 *
 * @extends Factory<HealthVideoTopic>
 */
final class HealthVideoTopicFactory extends Factory
{
    protected $model = HealthVideoTopic::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $mark = Str::lower(Str::random(10));

        return [
            'key' => "sample_{$mark}",
            'name_en' => "Healthy living {$mark}",
            'name_bn' => "সুস্থ জীবন {$mark}",
            'sort' => 1,
            'is_active' => true,
        ];
    }
}
