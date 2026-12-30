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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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
        private readonly Clock $clock,
    ) {}

    /** False: its file has not come yet. */
    public function handle(string $pieceId): bool
    {
        $piece = RecordingTrack::query()->find($pieceId);
        if ($piece === null || ! in_array($piece->status, [PieceStatus::Sealing->value, PieceStatus::Failed->value], true)) {
            return true;
        }
        if ($piece->file_id === null) {
            $lies = $this->intake->keys(PieceName::folder($piece->id));
            $key = array_key_first($lies);
            if ($key === null) {
                return false;
            }
            try {
                $this->seal($piece, $key);
            } catch (NotATrack $refused) {
                $this->countRefusal($pieceId, $lies[$key]);

                throw $refused;
            }
        }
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

    /** Counted for the file that lies there now; one that came before it counts no more (BringBackupInJob asks). */
    private function countRefusal(string $pieceId, CarbonImmutable $writtenAt): void
    {
        DB::transaction(function () use ($pieceId, $writtenAt): void {
            $row = RecordingTrack::query()->whereKey($pieceId)->lockForUpdate()->firstOrFail();
            $isTheSame = $row->seal_refused_from?->greaterThanOrEqualTo($writtenAt) === true;
            $row->forceFill(['seal_refusals' => $isTheSame ? min($row->seal_refusals + 1, 32_000) : 1, 'seal_refused_from' => $isTheSame ? $row->seal_refused_from : $this->clock->now()])->save();
        }, 3);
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
            'status' => PieceStatus::Sealing->value, 'failed_reason' => null, 'file_id' => $file->id, 'sha256' => hex2bin($file->sha256), 'sealed_at' => $this->clock->now(),
            'started_at' => $start, 'ended_at' => $row->ended_at ?? $start->addMilliseconds($duration), 'size_bytes' => $file->size_bytes, 'duration_ms' => $duration,
            'offset_ms' => max(0, (int) ($recording->started_at ?? $start)->diffInMilliseconds($start)), 'codec' => $clear->extension === 'webm' ? 'vp8' : ($clear->extension === 'mp4' ? 'h264' : 'opus'),
        ])->save();

        return true;
    }
}
