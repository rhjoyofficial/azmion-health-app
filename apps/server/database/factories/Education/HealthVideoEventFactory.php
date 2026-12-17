<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Modules\Education\Models\HealthVideoEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a guest play on the patient app, now, at standard quality. video_id is a plain uuid (no foreign key on a
 * partitioned table, plan-WP-05 decision 4); pass a real video id when a test needs one. The month of occurred_at must
 * have its partition (the migration makes them from core.partitions.first_month to a few months ahead).
 *
 * @extends Factory<HealthVideoEvent>
 */
final class HealthVideoEventFactory extends Factory
{
    protected $model = HealthVideoEvent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'occurred_at' => CarbonImmutable::now(),
            'video_id' => (string) Str::uuid7(),
            'user_id' => null,
            'event' => 'play',
            'low_data' => false,
            'surface' => 'patient_app',
        ];
    }
}
