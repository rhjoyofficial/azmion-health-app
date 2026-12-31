<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One run of one rule that deletes after its time (plan-WP-25 decision 9). Its id is `deletion_logs.job_run_id` of what it took.
 *
 * @property string $id
 * @property string $rule
 * @property string $setting
 * @property string $rule_value
 * @property 'counted'|'running'|'done'|'stopped'|'failed' $status
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $seen_at the last sign of a run that goes on
 * @property CarbonImmutable|null $finished_at
 * @property int $total
 * @property int $due
 * @property int $held
 * @property int $deleted
 * @property int $files
 * @property string|null $reason one word: why it only counted, stopped or failed
 * @property string|null $released_by
 * @property CarbonImmutable|null $released_at
 * @property string|null $release_reason
 */
final class RetentionRun extends Model implements DeclaresAuditFields
{
    use HasUuids;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @return array<string, AuditField> nothing of it is about a person */
    public function auditFields(): array
    {
        return array_fill_keys(['rule', 'status', 'due', 'released_at'], AuditField::Clear);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime', 'seen_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime', 'released_at' => 'immutable_datetime',
            'total' => 'integer', 'due' => 'integer', 'held' => 'integer', 'deleted' => 'integer', 'files' => 'integer',
        ];
    }
}
