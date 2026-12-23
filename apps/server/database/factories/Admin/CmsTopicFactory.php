<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Modules\Admin\Models\CmsTopic;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an active topic, first in the order, on no post.
 *
 * @extends Factory<CmsTopic>
 */
final class CmsTopicFactory extends Factory
{
    protected $model = CmsTopic::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'slug' => 'sample-topic-'.Str::lower(Str::random(10)),
            'name_bn' => 'নমুনা বিষয়',
            'name_en' => 'Sample topic',
            'sort' => 0,
            'is_active' => true,
        ];
    }

    /** Switched off: the public website does not show it. */
    public function off(): static
    {
        return $this->state(['is_active' => false]);
    }
}
