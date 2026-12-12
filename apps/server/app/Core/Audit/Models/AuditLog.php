<?php

declare(strict_types=1);

namespace App\Core\Audit\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One audit_logs row, for reading (history panel, exports). The table key is (id, occurred_at); id alone is unique.
 *
 * @property string $id
 * @property CarbonImmutable $occurred_at
 * @property string|null $actor_user_id
 * @property string|null $actor_role
 * @property string|null $acting_for_person_id
 * @property string|null $device_session_id
 * @property string $action
 * @property string $subject_type
 * @property string $subject_id
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property string|null $reason
 * @property string|null $request_id
 * @property string|null $ip
 */
final class AuditLog extends Model
{
    use ReadOnlyLog;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $hidden = ['row_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'before' => 'array',
            'after' => 'array',
        ];
    }
}
