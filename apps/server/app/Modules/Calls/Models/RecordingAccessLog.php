<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\RecordingAccessLogFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One viewing of a recording (spec/02 recording_access_logs, DR-23, RT-41). APPEND-ONLY except ended_at, written
 * once when the viewing ends. recording_id and user_id have no FK on purpose (the log outlives what it records,
 * plan-WP-04 decision 3): uuid attributes; basis_id is polymorphic.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $recording_id
 * @property string $user_id
 * @property string $role
 * @property string $purpose
 * @property string|null $reason
 * @property string|null $basis_type
 * @property string|null $basis_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $ended_at
 * @property string|null $ip
 * @property CarbonImmutable $created_at
 */
#[UseFactory(RecordingAccessLogFactory::class)]
final class RecordingAccessLog extends Model
{
    /** @use HasFactory<RecordingAccessLogFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'recording_access_logs';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
