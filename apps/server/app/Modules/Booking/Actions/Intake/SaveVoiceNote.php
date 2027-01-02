<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Intake;

use App\Core\Audit\AuditLogger;
use App\Core\Files\ContentType;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Events\VisitWordsChanged;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\SoundLength;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Keeps what a person said for the doctor (plan-WP-12 decision 24): one recording for a booking, a new one takes the place of the
 * old one. What the file is and how long it plays is read from its bytes, never from what the phone says. The file is stored,
 * encrypted, before the transaction and removed when that fails; the old sound goes once the new one is safe.
 */
final class SaveVoiceNote
{
    private const int MB = 1048576;

    /** A recorder that stops itself at the limit is often a little late. */
    private const int GRACE_MS = 2000;

    private const string FIELD = 'recording';

    public function __construct(
        private readonly OpenForm $open,
        private readonly FileStore $files,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws BookingProblem intake_closed, form_not_agreed (409), voice_not_sound, voice_too_long, voice_too_big (422)
     * @throws NotFoundHttpException this login does not act for the person, or the booking is not theirs
     */
    public function handle(User $writer, string $personId, string $bookingId, ?UploadedFile $recording): VoiceNote
    {
        // Before the file is read: nobody without a right makes the server work.
        $personId = $this->open->ask($writer, $personId, $bookingId, self::FIELD)->person_id;
        [$bytes, $seconds] = $this->sound($recording);
        try {
            // The bytes alone: the name the phone gave the file is not kept.
            $file = $this->files->store(ObjectPath::vault($personId), $bytes, uploadedBy: $writer->id);
        } catch (FileRefused $e) {
            throw self::refused($e->reason === 'size' ? 'voice_too_big' : 'voice_not_sound');
        }

        $isSaved = false;
        try {
            [$note, $old] = DB::transaction(function () use ($writer, $personId, $bookingId, $file, $seconds, &$isSaved): array {
                DB::afterCommit(function () use (&$isSaved): void {
                    $isSaved = true;
                });
                $booking = $this->open->hold($writer, $personId, $bookingId, self::FIELD);
                $before = VoiceNote::query()->where('booking_id', $booking->id)->lockForUpdate()->first();
                $before?->delete();
                // A new id: a link to the old recording must not play the new one.
                $note = VoiceNote::query()->create([
                    'booking_id' => $booking->id, 'file_id' => $file->id, 'duration_s' => $seconds, 'created_at' => $this->clock->now(),
                ]);
                DB::afterCommit(static fn () => VisitWordsChanged::dispatch($booking->id));
                $this->audit->audit('voice_note.saved', $note, after: ['file_id' => $file->id, 'duration_s' => $seconds, 'replaces_id' => $before?->id]);

                return [$note, $before === null ? null : StoredFile::query()->find($before->file_id)];
            }, 3);
        } catch (Throwable $e) {
            if (! $isSaved) {
                $this->files->delete($file, 'recording not kept');
            }

            throw $e;
        }
        if ($old !== null) {
            // The new recording is safe. Storage that fails here must not tell the person that it is not; the exception names no file.
            rescue(fn () => $this->files->delete($old, 'replaced by a new recording'));
        }

        return $note->refresh();
    }

    /** @return array{string, int} the bytes, and the whole seconds they play */
    private function sound(?UploadedFile $recording): array
    {
        if ($recording === null || ! $recording->isValid()) {
            $isTooBig = in_array($recording?->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);

            throw self::refused($isTooBig ? 'voice_too_big' : 'voice_not_sound');
        }
        if ($recording->getSize() > $this->settings->int('intake.voice_note.max_mb') * self::MB) {
            throw self::refused('voice_too_big');
        }
        $bytes = $recording->getContent();
        $isSound = str_starts_with((string) ContentType::sniff(substr($bytes, 0, ContentType::HEAD_BYTES)), 'audio/');
        $length = $isSound ? SoundLength::milliseconds($bytes) : null;
        if ($length === null || $length < 1) {
            throw self::refused('voice_not_sound');
        }
        $longest = $this->settings->int('intake.voice_note.max_seconds');
        if ($length > $longest * 1000 + self::GRACE_MS) {
            throw self::refused('voice_too_long');
        }

        return [$bytes, min($longest, max(1, (int) round($length / 1000)))];
    }

    private static function refused(string $problem): BookingProblem
    {
        return new BookingProblem($problem, 422, self::FIELD);
    }
}
