<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Calls\Contracts\RecordingBasis;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Enums\OpenFor;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use Generator;

/**
 * The one way to the plain bytes of a sealed piece (plan-WP-16, Interfaces). The consent for the named purpose is asked at every opening,
 * so what was taken back since the call counts at once. A machine that writes down what was said leaves one line for each consult.
 */
final class OpenPiece
{
    public function __construct(
        private readonly FileStore $files,
        private readonly AiListeningStatus $listening,
        private readonly DoctorConsentStatus $doctors,
        private readonly RecordingBasis $cases,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @return Generator<int, string> the bytes, 1 MB at a time
     *
     * @throws PieceShut before the first byte
     */
    public function bytes(string $pieceId, OpenFor $for): Generator
    {
        $piece = RecordingTrack::query()->find($pieceId);
        $recording = $piece === null ? null : Recording::query()->find($piece->recording_id);
        $file = $piece?->file_id === null ? null : StoredFile::query()->find($piece->file_id);
        if ($piece === null || $recording === null || $piece->status !== PieceStatus::Complete->value || $recording->status === 'deleted' || $file === null || $file->isDeleted()) {
            throw new PieceShut('gone');
        }
        $this->assertAllowed(Consult::query()->findOrFail($recording->consult_id), $recording, $for);
        if ($for === OpenFor::Transcript) {
            $this->note($recording);
        }

        return $this->files->chunks($file);
    }

    /** Taken back in the call: what was recorded until then stays shut for everybody until the lawyer has answered (decision 24). */
    public static function isShutByPatient(string $consultId): bool
    {
        return CallSession::query()->where('consult_id', $consultId)->where('end_reason', EndReason::ConsentWithdrawn->value)->exists();
    }

    private function assertAllowed(Consult $consult, Recording $recording, OpenFor $for): void
    {
        if (self::isShutByPatient($consult->id)) {
            throw new PieceShut('consent_withdrawn');
        }
        if ($for === OpenFor::Review && ! $this->cases->reviewIsOpen($consult->id)) {
            throw new PieceShut('no_review');
        }
        if ($for !== OpenFor::Transcript) {
            return;
        }
        // Only the proof of a consent by voice was kept: the talk was not to be recorded, so nobody listens in on the rest either.
        if ($recording->keep_from_ms !== null || ! $consult->ai_listening_allowed || ! $this->listening->isStillWanted($consult->person_id)) {
            throw new PieceShut('ai_off');
        }
        if ($consult->doctor_id === null || ! $this->doctors->isCurrent($consult->doctor_id)) {
            throw new PieceShut('doctor_consent');
        }
    }

    private function note(Recording $recording): void
    {
        $isFirst = Recording::query()->whereKey($recording->id)->whereNull('transcript_opened_at')->update(['transcript_opened_at' => $this->clock->now()]) === 1;
        if ($isFirst) {
            $this->audit->audit('recording.transcript_opened', $recording);
        }
    }
}
