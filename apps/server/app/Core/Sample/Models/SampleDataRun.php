<?php

declare(strict_types=1);

namespace App\Core\Sample\Models;

use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One sample:seed or sample:reset run (spec/02 sample_data_runs). Written only by SampleRunner.
 *
 * @property string $id
 * @property SampleAction $action
 * @property string $seed_version
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property SampleRunStatus $status
 * @property array<string, int>|null $counts
 * @property string|null $logins_file
 */
final class SampleDataRun extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'action' => SampleAction::class,
            'status' => SampleRunStatus::class,
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'counts' => 'array',
        ];
    }
}
