<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\RecordingReplayFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The copy of a recording that is watched (spec/02 recording_replays, plan-WP-16 decision 31): one of each kind serves everybody who may
 * watch and goes after expires_at. Who watched and why stands in recording_access_logs.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $recording_id
 * @property string $kind full, or sound alone
 * @property string $status
 * @property int $tries
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(RecordingReplayFactory::class)]
final class RecordingReplay extends Model
{
    /** @use HasFactory<RecordingReplayFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'recording_replays';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tries' => 'integer',
            'ready_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Recording, $this> */
    public function recording(): BelongsTo
    {
        return $this->belongsTo(Recording::class, 'recording_id');
    }
}
