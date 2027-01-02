<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Watching;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\CopyKind;
use App\Modules\Calls\Jobs\ComposeReplayJob;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingReplay;
use Illuminate\Support\Facades\DB;

/**
 * Finds the copy for watching, or has one made (plan-WP-16 decision 31): one of each kind serves everybody who may watch. The caller has
 * asked MayWatch. A copy that failed is tried again by the next person who asks.
 */
final class AskForCopy
{
    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    public function handle(string $recordingId, CopyKind $kind): RecordingReplay
    {
        return DB::transaction(function () use ($recordingId, $kind): RecordingReplay {
            // The recording is the row two people meet at.
            Recording::query()->whereKey($recordingId)->lockForUpdate()->firstOrFail();
            $copy = self::alive($recordingId, $kind);
            if ($copy === null) {
                $copy = RecordingReplay::query()->create([
                    'recording_id' => $recordingId, 'kind' => $kind->value, 'status' => 'queued', 'expires_at' => $this->clock->now()->addHours($this->settings->int('recordings.copy_hours')),
                ]);
                ComposeReplayJob::dispatch($copy->id)->afterCommit();
            }

            return $copy;
        }, 3);
    }

    public static function alive(string $recordingId, CopyKind $kind): ?RecordingReplay
    {
        return RecordingReplay::query()->where('recording_id', $recordingId)->where('kind', $kind->value)->whereIn('status', ['queued', 'composing', 'ready'])->first();
    }
}
