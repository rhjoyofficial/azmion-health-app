<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Watching;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingReplayFile;
use Illuminate\Support\Facades\DB;

/** Takes one copy away: its films go, the row stays and says `expired`. The recording itself is not touched. */
final class DropCopies
{
    public function __construct(private readonly FileStore $files) {}

    public function one(string $copyId, string $why): void
    {
        DB::transaction(function () use ($copyId, $why): void {
            $copy = RecordingReplay::query()->whereKey($copyId)->lockForUpdate()->first();
            if ($copy === null || $copy->status === 'expired') {
                return;
            }
            $copy->forceFill(['status' => 'expired'])->save();
            foreach (StoredFile::query()->whereIn('id', RecordingReplayFile::query()->where('replay_id', $copy->id)->select('file_id'))->whereNull('deleted_at')->get() as $file) {
                $this->files->delete($file, $why);
            }
        }, 3);
    }

    public function ofRecording(string $recordingId, string $why): void
    {
        RecordingReplay::query()->where('recording_id', $recordingId)->where('status', '<>', 'expired')->orderBy('id')->pluck('id')->each(fn (string $id) => $this->one($id, $why));
    }
}
