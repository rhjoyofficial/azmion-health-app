<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Models\DutyShift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A planned instant-GP shift of four hours, tomorrow.
 *
 * @extends Factory<DutyShift>
 */
final class DutyShiftFactory extends Factory
{
    protected $model = DutyShift::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $start = CarbonImmutable::now()->addDay()->setTime(9, 0);

        return [
            'kind' => 'instant_gp',
            'speciality_id' => null,
            'starts_at' => $start,
            'ends_at' => $start->addHours(4),
            'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka',
            'status' => 'planned',
            // A published, a cancelled and a closed shift each carry their time, who did it and the rate, as the database asks.
            'published_at' => fn (array $attributes): ?CarbonImmutable => in_array($attributes['status'], ['active', 'closed'], true) ? app(Clock::class)->now() : null,
            'published_by' => fn (array $attributes): ?string => $attributes['published_at'] !== null ? SystemActor::ID : null,
            'cancelled_at' => fn (array $attributes): ?CarbonImmutable => $attributes['status'] === 'cancelled' ? app(Clock::class)->now() : null,
            'cancelled_by' => fn (array $attributes): ?string => $attributes['cancelled_at'] !== null ? SystemActor::ID : null,
            'hourly_rate_taka' => fn (array $attributes): ?int => $attributes['status'] === 'closed' ? 400 : null,
            'created_by' => User::factory()->kind('staff'),
        ];
    }
}
