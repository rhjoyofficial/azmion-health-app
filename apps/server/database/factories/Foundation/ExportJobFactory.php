<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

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

    /** plan-WP-24: a report as a file, ordered by somebody of the staff. It names no person. */
    public function report(): static
    {
        return $this->state(fn (): array => ['kind' => 'admin_report', 'person_id' => null, 'format' => 'csv',
            'params' => ['report' => 'consults'], 'params_hash' => hash('sha256', (string) Str::uuid7())]);
    }

    /** plan-WP-08 decision 34: a finished export, downloaded $times times. */
    public function downloaded(int $times = 1): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'ready', 'download_count' => $times]);
    }
}
