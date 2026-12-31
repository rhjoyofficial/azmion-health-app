<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Files\Models\StoredFile;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;

/**
 * What the AI needs to know of a sealed piece of sound, as plain values: only this module uses its own models. The sound itself comes
 * through OpenPiece alone.
 *
 * @phpstan-type SoundPiece array{id: string, consultId: string, sessionId: string, participantId: string, speaker: 'doctor'|'patient'|'other', no: int, offsetMs: int, durationMs: int, bytes: int, soundHash: string}
 */
final class PieceFacts
{
    /** @return SoundPiece|null null: a picture, not sealed yet, or deleted */
    public function sound(string $pieceId): ?array
    {
        $piece = RecordingTrack::query()->whereKey($pieceId)->where('kind', 'audio')->where('status', PieceStatus::Complete->value)->first();
        $consultId = $piece === null ? null : Recording::query()->whereKey($piece->recording_id)->where('status', '<>', 'deleted')->value('consult_id');
        $file = $consultId === null ? null : StoredFile::query()->whereKey($piece?->file_id)->whereNull('deleted_at')->first();
        if ($piece === null || $file === null || ! is_string($consultId)) {
            return null;
        }
        $role = CallParticipant::query()->whereKey($piece->call_participant_id)->value('role');

        return [
            'id' => $piece->id, 'consultId' => $consultId, 'sessionId' => $piece->call_session_id, 'participantId' => $piece->call_participant_id,
            'speaker' => match ($role) {
                CallRole::Doctor->value => 'doctor',
                CallRole::Patient->value => 'patient',
                default => 'other',
            },
            'no' => $piece->piece_no, 'offsetMs' => (int) $piece->offset_ms, 'durationMs' => (int) $piece->duration_ms, 'bytes' => (int) $piece->size_bytes, 'soundHash' => $file->sha256,
        ];
    }

    /**
     * The piece of the same voice before this one or after it. Two that follow each other share some seconds.
     *
     * @param  SoundPiece  $piece
     * @return array{id: string, endMs: int}|null
     */
    public function beside(array $piece, int $step): ?array
    {
        $other = RecordingTrack::query()->where('call_participant_id', $piece['participantId'])->where('kind', 'audio')->where('piece_no', $piece['no'] + $step)->first();

        return $other === null ? null : ['id' => $other->id, 'endMs' => (int) $other->offset_ms + (int) $other->duration_ms];
    }
}
