<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Recording;

use App\Core\Files\FileStore;
use App\Core\Files\Intake;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Modules\Calls\Actions\Watching\DropCopies;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\ClearTrack;
use App\Modules\Calls\Support\NotATrack;
use App\Modules\Calls\Support\OpenPiece;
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
        private readonly DropCopies $copies,
        private readonly PieceTold $told,
        private readonly RefusedFiles $refused,
        private readonly Clock $clock,
    ) {}

    /** False: its file has not come yet. */
    public function handle(string $pieceId): bool
    {
        $piece = RecordingTrack::query()->find($pieceId);
        if ($piece === null || ! in_array($piece->status, [PieceStatus::Sealing->value, PieceStatus::Failed->value, PieceStatus::Complete->value], true)) {
            return true;
        }
        $isReplaced = $this->takeAll($piece);
        if ($piece->file_id === null) {
            return $piece->refresh()->status === PieceStatus::Deleted->value;
        }
        $isClear = $this->intake->keys(PieceName::folder($pieceId)) === [];
        $isNews = DB::transaction(function () use ($pieceId, $isReplaced, $isClear): bool {
            $row = RecordingTrack::query()->whereKey($pieceId)->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, [PieceStatus::Sealing->value, PieceStatus::Complete->value], true) || $row->file_id === null) {
                return false;
            }
            $isFirst = $row->status === PieceStatus::Sealing->value;
            $row->forceFill(['status' => PieceStatus::Complete->value, 'clear_deleted_at' => $isClear ? ($row->clear_deleted_at ?? $this->clock->now()) : null])->save();

            return $isFirst || $isReplaced;
        }, 3);
        if ($isNews) {
            $this->told->one(RecordingTrack::query()->findOrFail($pieceId));
        }

        return true;
    }

    /**
     * Everything that lies in clear for this piece, the largest first: a cut film that opens must not win over the whole one. A file larger
     * than what is sealed is sealed in its place; one of the same size or smaller goes; one that is no film waits, for RefusedFiles to say
     * when it may go.
     *
     * @return bool a larger file has taken the place of the sealed one
     *
     * @throws NotATrack nothing is sealed yet, and all that lies there was refused
     */
    private function takeAll(RecordingTrack $piece): bool
    {
        $lies = $this->intake->keys(PieceName::folder($piece->id));
        $sizes = [];
        foreach (array_keys($lies) as $key) {
            $sizes[$key] = $this->intake->size($key);
        }
        uksort($lies, static fn (string $a, string $b): int => [$sizes[$b], $a] <=> [$sizes[$a], $b]);
        $before = $piece->refused_files;
        $isOver = $piece->file_id !== null && $this->isOver($piece);
        $refused = [];
        $why = null;
        $isReplaced = false;
        foreach ($lies as $key => $writtenAt) {
            if (! $isOver && self::isLarger($sizes[$key], $piece)) {
                $hadFile = $piece->file_id !== null;
                try {
                    $isMine = $this->seal($piece, $key);
                } catch (NotATrack $no) {
                    $refused[$key] = $writtenAt;
                    $why = $no;

                    continue;
                }
                $isReplaced = $isReplaced || ($isMine && $hadFile);
                $piece->refresh();
                if ($piece->status !== PieceStatus::Deleted->value && self::isLarger($sizes[$key], $piece)) {
                    // Another worker was quicker with a shorter one: this one is taken in the next round.
                    continue;
                }
            } elseif (! $isOver && $sizes[$key] < $piece->size_bytes) {
                Log::critical('beside a sealed piece of a recording lay a smaller file, and it was deleted', ['piece' => $piece->id, 'sealed_bytes' => $piece->size_bytes, 'other_bytes' => $sizes[$key]]);
            }
            $this->intake->delete($key);
        }
        if ($refused !== [] || $before !== []) {
            DB::transaction(function () use ($piece, $before, $refused): void {
                $row = RecordingTrack::query()->whereKey($piece->id)->lockForUpdate()->firstOrFail();
                $row->forceFill(['refused_files' => $refused === [] ? new \stdClass : $this->refused->after($before, $refused, $this->clock->now())])->save();
            }, 3);
        }
        if ($why !== null && $piece->file_id === null) {
            throw $why;
        }

        return $isReplaced;
    }

    /** Nothing sealed yet: every file is. */
    private static function isLarger(int $bytes, RecordingTrack $piece): bool
    {
        return $piece->file_id === null || $bytes > (int) $piece->size_bytes;
    }

    /** Deleted at the end of its time, or shut because the consent was taken back: nothing more is added to it. */
    private function isOver(RecordingTrack $piece): bool
    {
        $recording = Recording::query()->findOrFail($piece->recording_id);

        return $recording->status === 'deleted' || OpenPiece::isShutByPatient($recording->consult_id);
    }

    /** False: another worker, or the end of the recording, was quicker, and what was sealed here is gone again. */
    private function seal(RecordingTrack $piece, string $key): bool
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
        $old = DB::transaction(fn (): string|false|null => $this->write($piece->id, $file, $clear, $recording), 3);
        if ($old === false) {
            $this->files->delete($file, 'another worker has sealed the same piece');

            return false;
        }
        if ($old !== null) {
            $why = 'a larger file of the same piece has taken its place';
            Log::warning($why, ['piece' => $piece->id, 'bytes' => $file->size_bytes]);
            $this->copies->ofRecording($recording->id, $why);
            $this->files->delete(StoredFile::query()->findOrFail($old), $why);
        }

        return true;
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

    /** @return string|false|null the sealed file whose place it took; null: there was none; false: it was not wanted any more */
    private function write(string $pieceId, StoredFile $file, ClearTrack $clear, Recording $recording): string|false|null
    {
        $row = RecordingTrack::query()->whereKey($pieceId)->lockForUpdate()->firstOrFail();
        $old = $row->file_id;
        if (! in_array($row->status, [PieceStatus::Sealing->value, PieceStatus::Failed->value, PieceStatus::Complete->value], true) || ! self::isLarger($file->size_bytes, $row)) {
            return false;
        }
        // A job whose answer never came has no times: then the room itself is the best we know.
        $start = $row->started_at ?? CallSession::query()->findOrFail($row->call_session_id)->started_at ?? $row->created_at;
        $duration = $clear->durationMs ?? (int) $start->diffInMilliseconds($row->ended_at ?? $start);
        $row->forceFill([
            // A complete one stays complete: whoever watches keeps a working piece.
            'status' => $old === null ? PieceStatus::Sealing->value : $row->status, 'failed_reason' => null, 'file_id' => $file->id, 'sha256' => hex2bin($file->sha256), 'sealed_at' => $this->clock->now(),
            'started_at' => $start, 'ended_at' => $row->ended_at === null || $old !== null ? $start->addMilliseconds($duration)->max($row->ended_at ?? $start) : $row->ended_at, 'size_bytes' => $file->size_bytes, 'duration_ms' => $duration,
            'offset_ms' => max(0, (int) ($recording->started_at ?? $start)->diffInMilliseconds($start)), 'codec' => $clear->extension === 'webm' ? 'vp8' : ($clear->extension === 'mp4' ? 'h264' : 'opus'),
        ])->save();

        return $old;
    }
}
