<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Recording;

use App\Core\Files\FileStore;
use App\Core\Files\Intake;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\PieceName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Takes pieces of a recording away for good: the sealed file and whatever lies in clear, and it looks that they are gone (plan-WP-16
 * decisions 24 and 29). The row stays: that there was a recording, and who watched it. Safe to run again after it broke off.
 */
final class DropPieces
{
    public function __construct(private readonly FileStore $files, private readonly Intake $intake, private readonly Clock $clock) {}

    /**
     * @param  'audio'|'video'|null  $kind  null: both
     * @param  string  $why  for the line in the audit of each file
     */
    public function handle(string $recordingId, string $why, ?string $kind = null): void
    {
        RecordingTrack::query()->where('recording_id', $recordingId)->where('status', '<>', PieceStatus::Deleted->value)
            ->when($kind !== null, fn ($query) => $query->where('kind', $kind))->orderBy('id')->pluck('id')
            ->each(fn (string $id) => $this->one($id, $why));
    }

    private function one(string $pieceId, string $why): void
    {
        $this->clear($pieceId);
        DB::transaction(function () use ($pieceId, $why): void {
            $piece = RecordingTrack::query()->whereKey($pieceId)->lockForUpdate()->firstOrFail();
            if ($piece->file_id !== null) {
                $file = StoredFile::query()->findOrFail($piece->file_id);
                if (! $file->isDeleted()) {
                    $this->files->delete($file, $why);
                }
            }
            $piece->forceFill(['status' => PieceStatus::Deleted->value, 'clear_deleted_at' => $piece->clear_deleted_at ?? $this->clock->now()])->save();
        }, 3);
    }

    /**
     * What lies in clear beside a sealed piece goes when it is no larger than what was sealed. A larger one may be the whole film: it stays
     * until the recording itself is deleted, the health page is red meanwhile, and somebody is called once a day.
     */
    public function besideSealed(string $pieceId): void
    {
        $piece = RecordingTrack::query()->findOrFail($pieceId);
        if ($piece->status === PieceStatus::Deleted->value) {
            $this->clear($pieceId);

            return;
        }
        $larger = [];
        foreach (array_keys($this->intake->keys(PieceName::folder($pieceId))) as $key) {
            $size = $this->intake->size($key);
            if ($piece->size_bytes === null || $size > $piece->size_bytes) {
                $larger[] = $size;

                continue;
            }
            if ($size < $piece->size_bytes) {
                Log::critical('beside a sealed piece of a recording lay a smaller file, and it was deleted', ['piece' => $pieceId, 'sealed_bytes' => $piece->size_bytes, 'other_bytes' => $size]);
            }
            $this->intake->delete($key);
        }
        if ($larger !== [] && Cache::add("calls:larger-piece:{$pieceId}", true, 86400)) {
            Log::critical('beside a sealed piece of a recording lies a larger file in clear, and it is kept', ['piece' => $pieceId, 'sealed_bytes' => $piece->size_bytes, 'other_bytes' => $larger]);
        }
    }

    public function clear(string $pieceId): void
    {
        foreach (array_keys($this->intake->keys(PieceName::folder($pieceId))) as $key) {
            $this->intake->delete($key);
        }
    }
}
