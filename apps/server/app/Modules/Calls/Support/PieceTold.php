<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Events\RecordingPieceSealed;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Support\Facades\DB;

/**
 * Tells the other modules about sealed pieces. A piece of a session whose yes is given by voice is held back until "Confirmed", then all of
 * them are told at once; so nobody works on words that may be deleted a minute later (plan-WP-16 decision 24).
 */
final class PieceTold
{
    public function one(RecordingTrack $piece): void
    {
        $session = CallSession::query()->findOrFail($piece->call_session_id);
        $recording = Recording::query()->findOrFail($piece->recording_id);
        if (($session->consent_until !== null && $session->consent_confirmed_at === null) || $recording->keep_from_ms !== null || $piece->status !== PieceStatus::Complete->value) {
            return;
        }
        $event = new RecordingPieceSealed($recording->consult_id, $recording->id, $piece->id, $piece->call_participant_id, $piece->kind === 'video' ? 'video' : 'audio',
            $piece->piece_no, (int) $piece->offset_ms, (int) $piece->duration_ms);
        DB::afterCommit(static fn () => event($event));
    }

    /** After "Confirmed": everything that waited. */
    public function waiting(string $sessionId): void
    {
        RecordingTrack::query()->where('call_session_id', $sessionId)->where('status', PieceStatus::Complete->value)->orderBy('id')->get()->each($this->one(...));
    }
}
