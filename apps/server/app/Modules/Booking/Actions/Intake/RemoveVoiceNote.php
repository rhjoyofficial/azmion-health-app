<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Intake;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Booking\Events\VisitWordsChanged;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Takes the recording of a booking away, the sound too (plan-WP-12 decision 24). Without one there is nothing to do: a second press
 * is no error. The sound goes inside the transaction, so when storage fails the recording is still shown and can be removed again:
 * nobody is told that their voice is gone while it is not.
 */
final class RemoveVoiceNote
{
    public function __construct(
        private readonly OpenForm $open,
        private readonly FileStore $files,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws BookingProblem intake_closed, form_not_agreed (409)
     * @throws NotFoundHttpException this login does not act for the person, or the booking is not theirs
     */
    public function handle(User $writer, string $personId, string $bookingId): void
    {
        DB::transaction(function () use ($writer, $personId, $bookingId): void {
            $booking = $this->open->hold($writer, $personId, $bookingId, 'recording');
            $note = VoiceNote::query()->where('booking_id', $booking->id)->lockForUpdate()->first();
            if ($note === null) {
                return;
            }
            $note->delete();
            DB::afterCommit(static fn () => VisitWordsChanged::dispatch($booking->id));
            $this->audit->audit('voice_note.removed', $note, ['file_id' => $note->file_id, 'duration_s' => $note->duration_s]);
            $file = StoredFile::query()->find($note->file_id);
            if ($file !== null) {
                $this->files->delete($file, 'removed by the patient side');
            }
        }, 3);
    }
}
