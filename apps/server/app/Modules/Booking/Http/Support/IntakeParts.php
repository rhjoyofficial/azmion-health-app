<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Booking\Actions\Intake\OpenForm;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\FormReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The form and the recording as the patient's side sees them: on the page of the steps and on the page of the booking. Null for
 * whoever may not open them (BookingParts::formClosed() says why), and for a booking that ended without one. What somebody other
 * than the person is shown here stands in the access log; the recording is logged when it is played.
 *
 * @phpstan-import-type Question from ReadIntake
 */
final class IntakeParts
{
    /** The signed address that plays a recording. */
    public const string SOUND_ROUTE = 'app.bookings.voice-notes.show';

    public function __construct(
        private readonly ReadIntake $read,
        private readonly OpenForm $open,
        private readonly BookingAccess $access,
        private readonly FormReader $reader,
        private readonly FileStore $files,
        private readonly SettingsService $settings,
    ) {}

    /** @return array<string, mixed>|null IntakeStep of types/booking-pages.d.ts */
    public function form(User $viewer, Booking $booking): ?array
    {
        if (! $this->access->opensForm($viewer, $booking->person_id)) {
            return null;
        }
        $intake = $this->read->handle($booking);
        $canWrite = $this->canWrite($booking);
        if ($intake['version'] === null && ! $canWrite) {
            return null;
        }
        if ($intake['answers'] !== []) {
            $this->reader->wasRead($viewer, $booking, $booking);
        }

        return [
            'questions' => $intake['questions'],
            'answers' => $intake['answers'],
            'version' => $intake['version'],
            'saveUrl' => $canWrite ? self::address('intake', $booking) : null,
            'earlier' => $intake['version'] === null ? $this->earlier($viewer, $booking, $intake['questions']) : null,
        ];
    }

    /** @return array<string, mixed>|null VoiceStep */
    public function voice(User $viewer, Booking $booking): ?array
    {
        if (! $this->access->opensForm($viewer, $booking->person_id)) {
            return null;
        }
        $note = $this->read->handle($booking)['voice'];
        $canWrite = $this->canWrite($booking);
        if ($note === null && ! $canWrite) {
            return null;
        }

        return [
            'note' => $note === null ? null : [
                ...$this->files->linkOrCheck(StoredFile::query()->findOrFail($note['fileId']), self::SOUND_ROUTE),
                'seconds' => $note['seconds'],
                'recordedAt' => $note['recordedAt'],
            ],
            'maxSeconds' => $this->settings->int('intake.voice_note.max_seconds'),
            'maxMb' => $this->settings->int('intake.voice_note.max_mb'),
            'uploadUrl' => $canWrite ? self::address('voice-note', $booking) : null,
            'removeUrl' => $canWrite && $note !== null ? self::address('voice-note', $booking) : null,
            'earlierGone' => $canWrite && $note === null && $this->saidBefore($viewer, $booking),
        ];
    }

    /** A booking that ran out still takes what somebody was typing (OpenForm), but its page offers no new writing. */
    private function canWrite(Booking $booking): bool
    {
        return $booking->status !== 'expired' && $this->open->isOpen($booking);
    }

    /**
     * What this login wrote for this person in a booking that ran out unpaid, so that nobody types it twice. Only answers this form
     * takes too.
     *
     * @param  list<Question>  $questions
     * @return array{answers: list<array{question: string, answer: string}>, writtenAt: string}|null EarlierWords
     */
    private function earlier(User $viewer, Booking $booking, array $questions): ?array
    {
        $form = IntakeForm::query()->where('submitted_by', $viewer->id)
            ->whereIn('booking_id', $this->ranOut($viewer, $booking))
            ->orderByDesc('submitted_at')->orderByDesc('id')->first();
        if ($form === null) {
            return null;
        }
        /** @var array<string, mixed> $written */
        $written = $form->answers_enc;
        /** @var CarbonImmutable $writtenAt */
        $writtenAt = $form->submitted_at;
        $answers = [];
        foreach ($questions as $question) {
            $answer = $written[$question['id']] ?? null;
            $fits = $question['type'] !== 'choice' || in_array($answer, array_column($question['options'], 'id'), true);
            if (is_string($answer) && $answer !== '' && $fits) {
                $answers[] = ['question' => $question['id'], 'answer' => $answer];
            }
        }

        return $answers === [] ? null : ['answers' => $answers, 'writtenAt' => $writtenAt->toIso8601ZuluString()];
    }

    /**
     * Did this login send a recording for this person in a booking that ran out unpaid? It is never taken over: a voice goes only to
     * the doctor it was spoken for.
     */
    private function saidBefore(User $viewer, Booking $booking): bool
    {
        return VoiceNote::query()->whereIn('booking_id', $this->ranOut($viewer, $booking))
            ->whereIn('file_id', StoredFile::query()->where('uploaded_by', $viewer->id)->select('id'))->exists();
    }

    /** @return Builder<Booking> the ids of the other bookings of this person that ran out unpaid, as far as this viewer may see them */
    private function ranOut(User $viewer, Booking $booking): Builder
    {
        return $this->access->visible($viewer, $booking->person_id)->where('status', 'expired')->whereKeyNot($booking->id)->select('id');
    }

    private static function address(string $what, Booking $booking): string
    {
        return "/app/people/{$booking->person_id}/bookings/{$booking->id}/{$what}";
    }
}
