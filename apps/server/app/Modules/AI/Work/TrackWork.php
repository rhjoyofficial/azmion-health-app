<?php

declare(strict_types=1);

namespace App\Modules\AI\Work;

use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiInputs;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Contracts\SoundShut;
use App\Modules\AI\Contracts\UnreadableAnswer;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Jobs\WriteDraftsJob;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\AnswerForm;
use App\Modules\AI\Support\Ending;
use App\Modules\AI\Support\MayListen;
use App\Modules\AI\Support\TalkText;
use App\Modules\AI\Support\VisitReader;
use App\Modules\Calls\Enums\OpenFor;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Calls\Support\OpenPiece;
use App\Modules\Calls\Support\PieceFacts;
use App\Modules\Calls\Support\PieceShut;

/**
 * What one person said in one piece of the recording (plan-WP-20 decision 14). The subject is the piece. The sound comes through
 * OpenPiece, which asks for every consent itself, beside our own questions. A larger file of the same piece is another sound.
 */
final class TrackWork implements AiWork
{
    /** The text is only there for the drafts, so it hangs on their switch. */
    public const string SWITCH = 'doctor.drafts';

    public const string SUBJECT = 'recording_track';

    private const int MOST_LINES = 2000;

    private const int LONGEST = 4000;

    /** The service takes sounds of up to ten minutes and of this size. */
    private const int MOST_SECONDS = 600;

    private const int MOST_BYTES = 8 * 1_048_576;

    public function __construct(
        private readonly PieceFacts $pieces,
        private readonly ConsultFacts $consults,
        private readonly OpenPiece $open,
        private readonly VisitReader $reader,
        private readonly TalkText $text,
    ) {}

    public function kind(): AiKind
    {
        return AiKind::Track;
    }

    public function subjectType(): string
    {
        return self::SUBJECT;
    }

    public function promptVersion(): string
    {
        return 'track-1';
    }

    /** Null also for a consult that is closed: nobody would read a draft any more. */
    public function about(string $subjectId): ?AiAbout
    {
        $piece = $this->pieces->sound($subjectId);
        $consult = $piece === null ? null : $this->consults->byId($piece['consultId']);
        if ($consult === null || $consult['bookingId'] === null || in_array($consult['status'], ConsultFacts::OVER, true)) {
            return null;
        }

        return $this->reader->about($consult['bookingId']);
    }

    public function inputs(string $subjectId, AiAbout $about): ?AiInputs
    {
        $piece = $this->pieces->sound($subjectId);

        return $piece === null ? null : new AiInputs(
            ['speaker' => $piece['speaker'], 'piece' => $piece['no'] - 1, 'seconds' => max(1, min(self::MOST_SECONDS, intdiv($piece['durationMs'] + 999, 1000)))],
            $this->reader->language($about), $piece['soundHash'], fn (): string => $this->sound($subjectId, $piece['bytes']),
        );
    }

    public function store(AiJob $job, AiAbout $about, array $result): void
    {
        $piece = $this->pieces->sound((string) $job->subject_id) ?? throw new UnreadableAnswer('segments');
        $lines = [];
        foreach (AnswerForm::rows($result, 'segments', self::MOST_LINES, ['start_ms', 'end_ms', 'text', 'language', 'confidence_bp'], mayBeEmpty: true) as $row) {
            $line = [
                'startMs' => AnswerForm::number($row, 'start_ms', self::MOST_SECONDS * 1000), 'endMs' => AnswerForm::number($row, 'end_ms', self::MOST_SECONDS * 1000),
                'text' => AnswerForm::text($row, 'text', self::LONGEST), 'language' => AnswerForm::word($row, 'language', ['bn', 'en']),
                'sure' => AnswerForm::number($row, 'confidence_bp', 10000),
            ];
            $lines[] = $line['endMs'] >= $line['startMs'] ? $line : throw new UnreadableAnswer('end_ms');
        }
        $this->text->replace($piece, $lines);
        // It may have been the last one.
        WriteDraftsJob::dispatch($piece['consultId'])->afterCommit();
    }

    /** @throws SoundShut */
    private function sound(string $pieceId, int $bytes): string
    {
        if ($bytes > self::MOST_BYTES) {
            throw new SoundShut(Ending::failed('too_big'));
        }
        try {
            return implode('', iterator_to_array($this->open->bytes($pieceId, OpenFor::Transcript), false));
        } catch (PieceShut $shut) {
            throw new SoundShut(match ($shut->why) {
                'gone', 'no_review' => Ending::failed('subject_gone'),
                'doctor_consent' => Ending::switchedOff(MayListen::DOCTOR_HAS_NOT_AGREED),
                'ai_off', 'consent_withdrawn' => Ending::switchedOff(MayListen::PERSON_SAID_NO),
            });
        }
    }
}
