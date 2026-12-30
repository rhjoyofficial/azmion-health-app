<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Work\BriefWork;
use App\Modules\Booking\Events\VisitWordsChanged;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A paid visit with a form and a recording, and what the AI says about it, for the tests of WP-20a. All words are made up. */
final class VisitAiFixtures
{
    /** What a patient wrote. No log, error, address or call that is not signed may ever repeat it. */
    public const string WROTE = 'Fever and cough for three days';

    public const string SAID = 'Coughs at night since Monday';

    /** What the AI makes of it. */
    public const string LINE = 'Fever and cough, three days';

    public static function service(): AiServiceFake
    {
        $ai = AiServiceFake::boot();
        $ai->results['voice_note_summary'] = ['summary' => [['text' => self::SAID, 'start_ms' => 1200, 'confidence_bp' => 7000]]];
        $ai->results['pre_visit_brief'] = ['lines' => [
            self::line('complaint', self::LINE, ['s1'], 9000), self::line('since', 'This week', ['s2'], 6000), self::line('other', 'Nothing said about medicines', [], 3000),
        ]];

        return $ai;
    }

    /** @param list<string> $refs @return array<string, mixed> */
    public static function line(string $section, string $text, array $refs, int $sure = 9000): array
    {
        return ['section' => $section, 'text' => $text, 'source_refs' => $refs, 'confidence_bp' => $sure];
    }

    /** Paid, today at 15:00 in Dhaka; the clock of the tests stands at 12:00. */
    public static function visit(User $booker, string $personId, string $doctorId, string $start = '2027-01-15 15:00'): Booking
    {
        return OfficeFixtures::confirmed($booker, $personId, $doctorId, $start);
    }

    /** The form, past the page of the patient, and the event that page sends. @param array<string, string>|null $answers */
    public static function writes(Booking $booking, ?array $answers = null): IntakeForm
    {
        $answers ??= ['q1' => self::WROTE, 'q2' => 'this_week'];
        $form = IntakeForm::query()->where('booking_id', $booking->id)->first();
        if ($form === null) {
            $form = IntakeForm::factory()->create(['booking_id' => $booking->id, 'answers_enc' => $answers]);
        } else {
            $form->update(['answers_enc' => $answers]);
        }
        VisitWordsChanged::dispatch($booking->id);

        return $form;
    }

    /** A new recording in the place of the old one. */
    public static function speaks(Booking $booking, string $sound = 'OggS made up sound'): VoiceNote
    {
        VoiceNote::query()->where('booking_id', $booking->id)->delete();
        $file = app(FileStore::class)->storeGenerated(ObjectPath::prescription((string) Str::uuid7(), 1), $sound, 'audio/ogg');
        $note = VoiceNote::factory()->create(['booking_id' => $booking->id, 'file_id' => $file->id, 'duration_s' => 42]);
        VisitWordsChanged::dispatch($booking->id);

        return $note;
    }

    /**
     * Another doctor has the visit now. The consult is held first, as every change of its doctor has to do (lock order of plan-WP-20).
     * Past the guards of the slots: nothing in the code does this yet.
     */
    public static function goesTo(string $bookingId, string $doctorId): void
    {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('consults')->where('booking_id', $bookingId)->update(['doctor_id' => $doctorId]);
        DB::table('bookings')->where('id', $bookingId)->update(['doctor_id' => $doctorId]);
        DB::statement('SET LOCAL session_replication_role = origin');
    }

    public static function consult(Booking $booking): string
    {
        return Consult::query()->where('booking_id', $booking->id)->sole()->id;
    }

    public static function brief(Booking $booking): ?AiDraft
    {
        return AiDraft::query()->where('consult_id', self::consult($booking))->where('kind', BriefWork::DRAFT)->where('status', 'ready')->first();
    }
}
