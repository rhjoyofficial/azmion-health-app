<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One film of a copy: one person of the call, sound and picture together (plan-WP-16 decision 31). The film itself is a sealed file.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $replay_id
 * @property string $call_participant_id
 * @property string $file_id
 * @property int $offset_ms where it begins in the recording
 * @property int $duration_ms
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class RecordingReplayFile extends Model
{
    use ModuleRecord;

    protected $table = 'recording_replay_files';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'offset_ms' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
