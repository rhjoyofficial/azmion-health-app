<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\DhakaTime;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * What the AI module may know of a visit (plan-WP-20 decisions 7 and 12), as plain values: only the Booking module uses its own models.
 * It sees with the eyes of the doctor of the booking: when that doctor may not read it now, there is no visit. No name, no phone and no
 * birth date leaves this class, and nobody's words but those of the form.
 *
 * @phpstan-import-type Question from ReadIntake
 *
 * @phpstan-type Visit array{bookingId: string, personId: string, doctorId: string, specialityId: string, startsAt: CarbonImmutable}
 * @phpstan-type VisitVoice array{id: string, seconds: int, soundHash: string}
 */
final class VisitFacts
{
    /** The youngest age that no longer belongs to the band. */
    private const array AGE_BANDS = ['under_1' => 1, '1_to_4' => 5, '5_to_11' => 12, '12_to_17' => 18, '18_to_39' => 40, '40_to_59' => 60];

    public function __construct(private readonly BookingAccess $access, private readonly ReadIntake $intake, private readonly FileStore $files) {}

    /** @return Visit|null */
    public function visit(string $bookingId): ?array
    {
        $booking = Booking::query()->find($bookingId);
        if ($booking?->doctor_id === null || ! $this->access->doctorMayRead($booking->doctor_id, $booking)) {
            return null;
        }

        return ['bookingId' => $booking->id, 'personId' => $booking->person_id, 'doctorId' => $booking->doctor_id,
            'specialityId' => $booking->speciality_id, 'startsAt' => $booking->scheduled_start ?? $booking->created_at];
    }

    public function bookingOfVoice(string $voiceNoteId): ?string
    {
        return VoiceNote::query()->whereKey($voiceNoteId)->value('booking_id');
    }

    /** @return array{formId: string, questions: list<Question>, answers: array<string, string>}|null null: nothing was saved */
    public function form(string $bookingId): ?array
    {
        $form = IntakeForm::query()->where('booking_id', $bookingId)->first(['id']);
        if ($form === null) {
            return null;
        }
        $read = $this->intake->handle(Booking::query()->findOrFail($bookingId));

        return ['formId' => $form->id, 'questions' => $read['questions'], 'answers' => array_column($read['answers'], 'answer', 'question')];
    }

    /** @return VisitVoice|null null: no recording, its sound is gone, or the scanner never found it clean (VoiceNoteIsClean tells when it has) */
    public function voice(string $bookingId): ?array
    {
        $note = VoiceNote::query()->where('booking_id', $bookingId)->first();
        $file = $note === null ? null : StoredFile::query()->whereKey($note->file_id)->whereNull('deleted_at')->first();

        return $note === null || $file === null || ! $file->wasFoundClean() ? null : ['id' => $note->id, 'seconds' => $note->duration_s, 'soundHash' => $file->sha256];
    }

    /** The bytes of the recording, opened. */
    public function sound(string $voiceNoteId): string
    {
        return $this->files->read(StoredFile::query()->findOrFail(VoiceNote::query()->findOrFail($voiceNoteId)->file_id));
    }

    /** The summary of a recording hangs on it (`voice_notes.summary_draft_id`). */
    public function nameSummary(string $voiceNoteId, string $draftId): void
    {
        VoiceNote::query()->whereKey($voiceNoteId)->update(['summary_draft_id' => $draftId]);
    }

    /**
     * Only a band, for the day of the consult: enough to understand the words, too little to find the person.
     *
     * @return array{age_band: string, sex: string}
     */
    public function person(string $personId, CarbonImmutable $on): array
    {
        $row = DB::table('persons')->where('id', $personId)->first(['birth_date', 'sex']);
        $age = $row?->birth_date === null ? null
            : max(0, (int) CarbonImmutable::parse($row->birth_date, 'UTC')->diffInYears(CarbonImmutable::parse(DhakaTime::date($on), 'UTC')));

        return ['age_band' => self::band($age), 'sex' => in_array($row?->sex, ['female', 'male', 'other'], true) ? $row->sex : 'unknown'];
    }

    /**
     * The bookings of paid visits with a doctor that begin in this time, soonest first, read one by one (index bookings_noshow_index).
     *
     * @return LazyCollection<int, string>
     */
    public function comingBetween(CarbonImmutable $from, CarbonImmutable $until): LazyCollection
    {
        return Booking::query()->toBase()->where('status', BookingStatus::Confirmed->value)->whereNotNull('doctor_id')
            ->whereBetween('scheduled_start', [$from, $until])->orderBy('scheduled_start')->select('id')->cursor()
            ->map(static fn (object $row): string => (string) $row->id);
    }

    private static function band(?int $age): string
    {
        if ($age === null) {
            return 'unknown';
        }
        foreach (self::AGE_BANDS as $band => $end) {
            if ($age < $end) {
                return $band;
            }
        }

        return '60_and_over';
    }
}
