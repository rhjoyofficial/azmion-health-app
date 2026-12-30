<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Recording;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Calls\Actions\Watching\DropCopies;
use App\Modules\Calls\Contracts\RecordingBasis;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\OpenPiece;
use Illuminate\Support\Facades\DB;

/**
 * Deletes one recording whose time is over, or its picture alone (plan-WP-16 decision 29). The rows stay: that there was one, and who
 * watched it. A legal hold, an open case or an open request keeps it; so does a consent that was taken back in the call, until the lawyer
 * has said what happens to such recordings. Whoever places a hold and this delete meet at the person (race C8): the hold wins, or the
 * files were gone before it.
 */
final class DeleteOldRecording
{
    public function __construct(
        private readonly ConsultRows $rows,
        private readonly LegalHolds $holds,
        private readonly RecordingBasis $cases,
        private readonly DropPieces $drop,
        private readonly DropCopies $copies,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** Whether something was deleted. */
    public function handle(string $recordingId): bool
    {
        $consultId = Recording::query()->whereKey($recordingId)->value('consult_id');
        if (! is_string($consultId)) {
            return false;
        }
        // The decision and the change of the row in one transaction, the files after it: a file cannot come back when a transaction fails.
        $what = DB::transaction(function () use ($recordingId, $consultId): ?string {
            $personId = Consult::query()->whereKey($consultId)->value('person_id');
            DB::table('persons')->where('id', $personId)->lockForUpdate()->first(['id']);
            $this->rows->lock($consultId);
            $recording = Recording::query()->whereKey($recordingId)->lockForUpdate()->firstOrFail();
            $now = $this->clock->now();
            if ($recording->deleted_at !== null || $this->holds->blocks((string) $personId) || $this->cases->keeps($consultId, $recording->id) || OpenPiece::isShutByPatient($consultId)) {
                return null;
            }
            if ($recording->retention_until->lessThanOrEqualTo($now)) {
                $before = $recording->status;
                $recording->forceFill(['status' => 'deleted', 'deleted_at' => $now])->save();
                $this->audit->audit('recording.deleted', $recording, ['status' => $before], ['status' => 'deleted'], 'the time it is kept is over');

                return 'all';
            }
            if ($recording->video_retention_until?->lessThanOrEqualTo($now) === true) {
                // The date goes with the picture: from now on it is a recording of the sound, and it is not looked at every night.
                $recording->forceFill(['mode' => 'audio_only', 'video_retention_until' => null])->save();
                $this->audit->audit('recording.picture_deleted', $recording, ['mode' => 'audio_video'], ['mode' => 'audio_only'], 'the time the picture is kept is over');

                return 'video';
            }

            return null;
        }, 3);
        if ($what === null) {
            return false;
        }
        $this->copies->ofRecording($recordingId, 'the recording was deleted');
        $this->drop->handle($recordingId, 'the time it is kept is over', $what === 'video' ? 'video' : null);

        return true;
    }
}
