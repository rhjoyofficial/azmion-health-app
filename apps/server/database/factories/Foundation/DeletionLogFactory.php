<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Modules\Foundation\Models\DeletionLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DeletionLog>
 */
final class DeletionLogFactory extends Factory
{
    protected $model = DeletionLog::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'data_type' => 'vault_items',
            'record_id' => (string) Str::uuid7(),
            'method' => 'deleted',
            'trigger' => 'retention',
            'rule_key' => 'retention.health_records.years_after_last_activity',
            'rule_value' => '10',
            'files_deleted' => 0,
            'job_run_id' => (string) Str::uuid7(),
            'deleted_at' => CarbonImmutable::now(),
        ];
    }
}
