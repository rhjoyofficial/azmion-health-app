<?php

declare(strict_types=1);

namespace App\Modules\AI\Work;

use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiInputs;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Jobs\PrepareVisitJob;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\AnswerForm;
use App\Modules\AI\Support\Drafts;
use App\Modules\AI\Support\VisitReader;
use App\Modules\Booking\Support\VisitFacts;

/** Three lines at most of what the patient said for the doctor (plan-WP-20 decision 11, FR-BKG-08). The subject is the recording. */
final class VoiceNoteWork implements AiWork
{
    public const string DRAFT = 'voice_note_summary';

    public const string SWITCH = 'doctor.voice_note_summary';

    private const int MOST_LINES = 3;

    private const int LONGEST = 500;

    /** The service takes sounds of up to ten minutes. */
    private const int MOST_SECONDS = 600;

    public function __construct(private readonly VisitFacts $visits, private readonly VisitReader $reader, private readonly Drafts $drafts) {}

    public function kind(): AiKind
    {
        return AiKind::VoiceNoteSummary;
    }

    public function subjectType(): string
    {
        return 'voice_note';
    }

    public function promptVersion(): string
    {
        return 'voice-note-1';
    }

    public function about(string $subjectId): ?AiAbout
    {
        $bookingId = $this->visits->bookingOfVoice($subjectId);

        return $bookingId === null ? null : $this->reader->about($bookingId);
    }

    public function inputs(string $subjectId, AiAbout $about): ?AiInputs
    {
        $bookingId = $this->visits->bookingOfVoice($subjectId);
        $voice = $bookingId === null ? null : $this->visits->voice($bookingId);
        if ($bookingId === null || $voice === null) {
            return null;
        }

        return new AiInputs(
            ['person' => $this->reader->person($bookingId), 'seconds' => max(1, min(self::MOST_SECONDS, $voice['seconds']))],
            $this->reader->language($about), $voice['soundHash'], fn (): string => $this->visits->sound($subjectId),
        );
    }

    public function store(AiJob $job, AiAbout $about, array $result): void
    {
        $lines = array_map(static fn (array $row): array => [
            'section' => 'summary', 'text' => AnswerForm::text($row, 'text', self::LONGEST), 'sure' => AnswerForm::number($row, 'confidence_bp', 10000),
            'sources' => [['type' => 'voice_note', 'id' => (string) $job->subject_id, 'key' => null]],
            'more' => ['start_ms' => AnswerForm::number($row, 'start_ms', self::MOST_SECONDS * 1000)],
        ], AnswerForm::rows($result, 'summary', self::MOST_LINES, ['text', 'start_ms', 'confidence_bp']));
        $draft = $this->drafts->keep($job, $about, self::DRAFT, (string) $job->input_hash, $lines, [VisitReader::name(['type' => 'voice_note', 'id' => (string) $job->subject_id, 'key' => null])]);
        $this->visits->nameSummary((string) $job->subject_id, $draft->id);
        // The brief waited for it, or was made without it.
        PrepareVisitJob::dispatch((string) $this->visits->bookingOfVoice((string) $job->subject_id))->afterCommit();
    }
}
