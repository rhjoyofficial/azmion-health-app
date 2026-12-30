<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Recording;

use App\Core\Files\FileStore;
use App\Core\Files\Intake;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\ClearTrack;
use App\Modules\Calls\Support\NotATrack;
use App\Modules\Calls\Support\PieceName;
use App\Modules\Calls\Support\PieceTold;
use App\Modules\Calls\Support\RefusedFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Takes the clear file of one piece out of `intake` (plan-WP-16 decision 27): looks what it is, seals it into `recordings`, reads it back
 * once, writes that down, deletes the clear one and looks that it is gone. Two workers may do it at once and it may break off anywhere:
 * each writes an object of its own, the row takes one of them, and the next run goes on where this one stopped (race C7).
 */
final class SealPiece
{
    public function __construct(
        private readonly Intake $intake,
        private readonly FileStore $files,
        private readonly DropPieces $drop,
        private readonly PieceTold $told,
        private readonly RefusedFiles $refused,
        private readonly Clock $clock,
    ) {}

    /** False: its file has not come yet. */
    public function handle(string $pieceId): bool
    {
        $piece = RecordingTrack::query()->find($pieceId);
        if ($piece?->status === PieceStatus::Complete->value) {
            // The same file was brought once more after the first one was sealed: a clear one never stays.
            $this->tellOthers($pieceId);
            $this->drop->clear($pieceId);

            return true;
        }
        if ($piece === null || ! in_array($piece->status, [PieceStatus::Sealing->value, PieceStatus::Failed->value], true)) {
            return true;
        }
        if ($piece->file_id === null) {
            if (! $this->sealOne($piece)) {
                return false;
            }
        }
        $this->tellOthers($pieceId);
        $this->drop->clear($pieceId);
        $isComplete = DB::transaction(function () use ($pieceId): bool {
            $row = RecordingTrack::query()->whereKey($pieceId)->lockForUpdate()->firstOrFail();
            if ($row->status !== PieceStatus::Sealing->value || $row->file_id === null) {
                return false;
            }
            $row->forceFill(['status' => PieceStatus::Complete->value, 'clear_deleted_at' => $this->clock->now()])->save();

            return true;
        }, 3);
        if ($isComplete) {
            $this->told->one(RecordingTrack::query()->findOrFail($pieceId));
        }

        return true;
    }

    private function seal(RecordingTrack $piece, string $key): void
    {
        $recording = Recording::query()->findOrFail($piece->recording_id);
        $stream = $this->intake->open($key);
        try {
            $clear = ClearTrack::of($piece->kind === 'video' ? 'video' : 'audio', $stream);
            $file = $this->files->storeGenerated(ObjectPath::recordingTrack(
                $recording->consult_id, $piece->call_session_id, $piece->call_participant_id, $piece->kind, $piece->egress_id ?? 'late', $clear->extension,
            ), $stream, $clear->mime);
        } finally {
            fclose($stream);
        }
        $this->readBack($file);
        $isMine = DB::transaction(fn (): bool => $this->write($piece->id, $file, $clear, $recording), 3);
        if (! $isMine) {
            $this->files->delete($file, 'another worker has sealed the same piece');
        }
    }

    /**
     * Every file of the piece is tried, the oldest first: a broken upload must not hide the good copy of the backup folder.
     *
     * @return bool false: nothing has come yet
     *
     * @throws NotATrack all that lies there was refused
     */
    private function sealOne(RecordingTrack $piece): bool
    {
        $lies = $this->intake->keys(PieceName::folder($piece->id));
        uksort($lies, static fn (string $a, string $b): int => [$lies[$a], $a] <=> [$lies[$b], $b]);
        $why = null;
        foreach (array_keys($lies) as $key) {
            try {
                $this->seal($piece, $key);

                return true;
            } catch (NotATrack $refused) {
                $why = $refused;
            }
        }
        if ($why !== null) {
            DB::transaction(function () use ($piece, $lies): void {
                $row = RecordingTrack::query()->whereKey($piece->id)->lockForUpdate()->firstOrFail();
                $row->forceFill(['refused_files' => $this->refused->after($row->refused_files, $lies, $this->clock->now())])->save();
            }, 3);

            throw $why;
        }

        return false;
    }

    /** What lies there is deleted next. A file of another size is no copy of what was sealed: somebody has to hear of that. */
    private function tellOthers(string $pieceId): void
    {
        $sealed = RecordingTrack::query()->whereKey($pieceId)->value('size_bytes');
        foreach (array_keys($this->intake->keys(PieceName::folder($pieceId))) as $key) {
            if ($sealed !== null && ($size = $this->intake->size($key)) !== $sealed) {
                Log::critical('beside a sealed piece of a recording lay another file of another size, and it was deleted', ['piece' => $pieceId, 'sealed_bytes' => $sealed, 'other_bytes' => $size]);
            }
        }
    }

    /** What was written must open again, before the clear one goes. */
    private function readBack(StoredFile $file): void
    {
        $hash = hash_init('sha256');
        foreach ($this->files->chunks($file) as $bytes) {
            hash_update($hash, $bytes);
        }
        if (! hash_equals($file->sha256, hash_final($hash))) {
            throw new RuntimeException("the sealed piece {$file->id} does not open to what was sealed");
        }
    }

    private function write(string $pieceId, StoredFile $file, ClearTrack $clear, Recording $recording): bool
    {
        $row = RecordingTrack::query()->whereKey($pieceId)->lockForUpdate()->firstOrFail();
        if ($row->file_id !== null || ! in_array($row->status, [PieceStatus::Sealing->value, PieceStatus::Failed->value], true)) {
            return false;
        }
        // A job whose answer never came has no times: then the room itself is the best we know.
        $start = $row->started_at ?? CallSession::query()->findOrFail($row->call_session_id)->started_at ?? $row->created_at;
        $duration = $clear->durationMs ?? (int) $start->diffInMilliseconds($row->ended_at ?? $start);
        $row->forceFill([
            'status' => PieceStatus::Sealing->value, 'failed_reason' => null, 'refused_files' => new \stdClass, 'file_id' => $file->id, 'sha256' => hex2bin($file->sha256), 'sealed_at' => $this->clock->now(),
            'started_at' => $start, 'ended_at' => $row->ended_at ?? $start->addMilliseconds($duration), 'size_bytes' => $file->size_bytes, 'duration_ms' => $duration,
            'offset_ms' => max(0, (int) ($recording->started_at ?? $start)->diffInMilliseconds($start)), 'codec' => $clear->extension === 'webm' ? 'vp8' : ($clear->extension === 'mp4' ? 'h264' : 'opus'),
        ])->save();

        return true;
    }
}
