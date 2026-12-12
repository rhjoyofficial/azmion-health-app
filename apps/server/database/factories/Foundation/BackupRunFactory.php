<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Modules\Foundation\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupRun>
 */
final class BackupRunFactory extends Factory
{
    protected $model = BackupRun::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'db_dump',
            'started_at' => CarbonImmutable::now(),
            'status' => 'running',
            'target' => 'backups/db/'.fake()->date('Y-m-d').'.dump',
        ];
    }
}
