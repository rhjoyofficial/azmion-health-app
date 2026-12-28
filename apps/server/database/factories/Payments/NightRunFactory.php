<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\NightRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the payments of tonight, just started.
 *
 * @extends Factory<NightRun>
 */
final class NightRunFactory extends Factory
{
    protected $model = NightRun::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'night' => fn () => CarbonImmutable::now()->toDateString(),
            'part' => 'payments',
            'started_at' => fn () => CarbonImmutable::now(),
            'moved_at' => fn (array $attributes) => $attributes['started_at'],
        ];
    }
}
