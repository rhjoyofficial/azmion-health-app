<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a patient asks for a copy of their own data.
 *
 * @extends Factory<ExportJob>
 */
final class ExportJobFactory extends Factory
{
    protected $model = ExportJob::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'my_data',
            'requested_by' => User::factory(),
            'person_id' => Person::factory(),
            'params' => ['format' => 'json'],
            'status' => 'queued',
        ];
    }

    /** plan-WP-08 decision 34: a finished export, downloaded $times times. */
    public function downloaded(int $times = 1): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'ready', 'download_count' => $times]);
    }
}
