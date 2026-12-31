<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Events\RecordingPieceSealed;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Support\Str;

/** The recording of a call as WP-16b leaves it, for the tests of WP-20b: sealed pieces, and the word that one is there. All words are made up. */
final class TalkFixtures
{
    /** What a patient says in the call. No log, error, address or call that is not signed may ever repeat it. */
    public const string SAID = 'It hurts under the ribs since the wedding';

    private const int PIECE_MS = 300_000;

    /** Two pieces of one person overlap by five seconds. */
    private const int STEP_MS = 295_000;

    /** @param  array<string, CallParticipant>  $people  by role */
    private function __construct(public readonly string $consultId, public readonly CallSession $session, public readonly Recording $recording, public readonly array $people) {}

    public static function on(Booking $booking): self
    {
        $consultId = VisitAiFixtures::consult($booking);
        $session = CallSession::factory()->create(['consult_id' => $consultId]);
        $people = [];
        foreach (['doctor', 'patient', 'caregiver'] as $role) {
            $people[$role] = CallParticipant::factory()->create(['call_session_id' => $session->id, 'role' => $role]);
        }

        return new self($consultId, $session, Recording::factory()->create(['consult_id' => $consultId, 'status' => 'processing']), $people);
    }

    /** A sealed piece, and nobody was told yet. @param array<string, mixed> $values */
    public function sealed(string $role, int $no = 1, string $sound = 'OggS a made up voice', array $values = []): RecordingTrack
    {
        $now = app(Clock::class)->now();

        return RecordingTrack::factory()->create([
            'recording_id' => $this->recording->id, 'call_participant_id' => $this->people[$role]->id, 'piece_no' => $no, 'status' => 'complete',
            'started_at' => $now, 'ended_at' => $now, 'offset_ms' => ($no - 1) * self::STEP_MS, 'duration_ms' => self::PIECE_MS, 'clear_deleted_at' => $now,
            ...$this->content($sound), ...$values,
        ]);
    }

    /** ...and the AI is told. */
    public function piece(string $role, int $no = 1, string $sound = 'OggS a made up voice'): RecordingTrack
    {
        $piece = $this->sealed($role, $no, $sound);
        $this->tell($piece);

        return $piece;
    }

    /** A larger file has taken the place of the one that was sealed (SealPiece). */
    public function larger(RecordingTrack $piece, string $sound = 'OggS a made up voice, and longer'): void
    {
        $piece->forceFill($this->content($sound))->save();
        $this->tell($piece);
    }

    public function tell(RecordingTrack $piece): void
    {
        app()->forgetScopedInstances();
        RecordingPieceSealed::dispatch($this->consultId, $this->recording->id, $piece->id, $piece->call_participant_id, $piece->kind, $piece->piece_no, (int) $piece->offset_ms, (int) $piece->duration_ms);
    }

    /** @return array<string, mixed> a line as the service hears it; the times count from the beginning of the piece */
    public static function heard(string $text, int $start = 1000, ?int $end = null): array
    {
        return ['start_ms' => $start, 'end_ms' => $end ?? $start + 2000, 'text' => $text, 'language' => 'bn', 'confidence_bp' => 9000];
    }

    /**
     * What stands in our database, in the order of the talk.
     *
     * @return list<string> "patient 1000 the words"
     */
    public function lines(): array
    {
        return TranscriptSegment::query()->where('consult_id', $this->consultId)->orderBy('start_ms')->orderBy('seq')->get()
            ->map(fn (TranscriptSegment $line): string => "{$line->speaker_side} {$line->start_ms} {$line->text_enc}")->values()->all();
    }

    /** @return array<string, mixed> */
    private function content(string $sound): array
    {
        $file = app(FileStore::class)->storeGenerated(ObjectPath::prescription((string) Str::uuid7(), 1), $sound, 'audio/ogg');

        return ['file_id' => $file->id, 'sha256' => hex2bin($file->sha256), 'size_bytes' => strlen($sound), 'sealed_at' => app(Clock::class)->now()];
    }
}
