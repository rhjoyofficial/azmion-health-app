<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * One piece of the sound or the picture of one person lies sealed in the store (plan-WP-16, Interfaces). It leaves after the commit and
 * may come twice: `pieceId` names exactly one piece, so whoever works with it keys on that. A piece of a call whose consent is given by
 * voice is told only after "Confirmed". The bytes come through `Support\OpenPiece` alone, which asks for the consent every time.
 */
final readonly class RecordingPieceSealed
{
    use Dispatchable;

    /** @param  'audio'|'video'  $kind */
    public function __construct(
        public string $consultId,
        public string $recordingId,
        public string $pieceId,
        public string $participantId,
        public string $kind,
        public int $pieceNo,
        public int $offsetMs,
        public int $durationMs,
    ) {}
}
