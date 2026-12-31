<?php

declare(strict_types=1);

namespace App\Modules\AI\Work;

use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiInputs;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Contracts\UnreadableAnswer;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\AnswerForm;
use App\Modules\AI\Support\Drafts;
use App\Modules\AI\Support\Forbidden;
use App\Modules\AI\Support\HeardMedicines;
use App\Modules\AI\Support\SaidWords;
use App\Modules\AI\Support\TalkProgress;
use App\Modules\AI\Support\TalkText;
use App\Modules\AI\Support\VisitReader;
use App\Modules\Calls\Support\ConsultFacts;
use LogicException;

/**
 * One of the three drafts after a call: the note, the prescription, the advice (plan-WP-20 decisions 17 and 18). The subject is the consult.
 * The talk goes out as numbered lines and nothing in it is an order: an answer has one form, and a line of it that names no line of this
 * talk carries the mark `no_source`. Who spoke is known from the track of the recording, and what the doctor said is proven by the words of
 * their own lines (SaidWords), never by the citation. It is a proposal, the doctor's own save goes through the doors of the note and the prescription.
 *
 * @phpstan-import-type Line from Drafts
 */
final class ConsultDraftWork implements AiWork
{
    public const string SWITCH = 'doctor.drafts';

    /** @var array<string, list<string>> */
    private const array SECTIONS = [
        'soap_draft' => ['subjective', 'objective', 'assessment', 'plan'], 'rx_draft' => ['rx_item', 'test'], 'care_plan_draft' => ['advice', 'follow_up'],
    ];

    /** `ai_drafts.kind` */
    private const array DRAFTS = ['soap_draft' => 'soap', 'rx_draft' => 'prescription', 'care_plan_draft' => 'care_plan'];

    private const array NOT_HEARD = ['allergies', 'medicines_now', 'pregnancy', 'follow_up'];

    private const int MOST_ITEMS = 60;

    private const int LONGEST = 2000;

    /** A line that names half the talk as its source names none. */
    private const int MOST_SOURCES = 6;

    /** What these say is said by the doctor, or it carries the mark `warning`. */
    private const array OF_DOCTOR = ['plan', 'test', 'advice', 'follow_up'];

    public function __construct(
        private readonly AiKind $kind,
        private readonly ConsultFacts $consults,
        private readonly VisitReader $reader,
        private readonly TalkText $text,
        private readonly TalkProgress $progress,
        private readonly HeardMedicines $medicines,
        private readonly Drafts $drafts,
    ) {}

    public static function draftKind(AiKind $kind): string
    {
        return self::DRAFTS[$kind->value] ?? throw new LogicException("{$kind->value} is no draft after a call");
    }

    public function kind(): AiKind
    {
        return $this->kind;
    }

    public function subjectType(): string
    {
        return 'consult';
    }

    public function promptVersion(): string
    {
        return 'draft-1';
    }

    /** Null also for a consult that is closed: its notes are locked, so the answer is thrown away (R6). */
    public function about(string $subjectId): ?AiAbout
    {
        $consult = $this->consults->byId($subjectId);

        return $consult === null || $consult['bookingId'] === null || in_array($consult['status'], ConsultFacts::OVER, true) ? null : $this->reader->about($consult['bookingId']);
    }

    /** No form and no earlier paper goes with it: a draft says what was said, and the brief says the rest. */
    public function inputs(string $subjectId, AiAbout $about): ?AiInputs
    {
        $lines = $this->text->lines($subjectId);

        return $lines === [] ? null : new AiInputs([
            'person' => $this->reader->person((string) $this->consults->bookingOf($subjectId)),
            'lines' => array_map(static fn (array $line): array => ['n' => $line['n'], 'speaker' => $line['speaker'], 'text' => $line['text']], $lines),
            'sources' => [],
            // The patient reads the advice, whatever the language of the doctor's pages.
        ], $this->kind === AiKind::AdviceDraft ? 'bn' : $this->reader->language($about));
    }

    public function store(AiJob $job, AiAbout $about, array $result): void
    {
        $consultId = (string) $job->subject_id;
        $talk = array_column($this->text->lines($consultId), null, 'n');
        $missing = $this->progress->of($consultId)->missingMs;
        $answer = AnswerForm::parts($result, ['items', 'not_heard']);
        $forbidden = new Forbidden($talk);
        $lines = $cited = [];
        foreach (AnswerForm::rows(['items' => $answer['items']], 'items', self::MOST_ITEMS, ['section', 'text', 'medicine', 'source_lines', 'confidence_bp'], mayBeEmpty: true) as $row) {
            $named = array_unique(AnswerForm::numbers($row, 'source_lines', self::MOST_SOURCES));
            $sources = array_values(array_intersect_key($talk, array_flip($named)));
            $section = AnswerForm::word($row, 'section', self::SECTIONS[$this->kind->value] ?? []);
            $text = AnswerForm::text($row, 'text', self::LONGEST);
            $line = [
                'section' => $section, 'text' => $text, 'sure' => AnswerForm::number($row, 'confidence_bp', 10000),
                'sources' => [], 'segments' => array_column($sources, 'id'), 'flags' => $missing > 0 ? ['missing_part'] : [],
            ];
            if ($section === 'rx_item') {
                $line['more'] = ['medicine' => HeardMedicines::read($row['medicine'])];
            } elseif ($row['medicine'] !== null) {
                throw new UnreadableAnswer('medicine');
            } else {
                $doctor = array_values(array_filter($sources, static fn (array $one): bool => $one['speaker'] === 'doctor'));
                $isDoctors = in_array($section, self::OF_DOCTOR, true);
                $said = new SaidWords(array_column($isDoctors && $doctor !== [] ? $doctor : $sources, 'text'));
                $line['text'] = $said->clean($text, $isDoctors);
                $isUnclear = $line['text'] !== SaidWords::normal($text);
                $line['more'] = ['unclear' => $isUnclear];
                if ($isUnclear || ($isDoctors && $sources !== [] && ($doctor === [] || ($section === 'test' && (! $said->hasName($text) || $forbidden->lines([$text], [], true) !== []))))) {
                    $line['flags'][] = 'warning';
                }
            }
            if ($sources !== [] && count($sources) < count($named)) {
                // It made one of its sources up.
                $line['flags'][] = 'warning';
            }
            $cited[] = $sources;
            $lines[] = $line;
        }
        $notHeard = array_values(array_unique(array_map(static fn (string $one): string => in_array($one, self::NOT_HEARD, true) ? $one : throw new UnreadableAnswer('not_heard'),
            AnswerForm::names($answer, 'not_heard'))));
        if (! $this->medicines->asksPregnancy((string) $about->personId)) {
            $notHeard = array_values(array_diff($notHeard, ['pregnancy']));
        }
        $this->drafts->keep($job, $about, self::draftKind($this->kind), (string) $job->input_hash, $this->medicines->match($consultId, $lines, $cited, $talk), [], ['missing_ms' => $missing, 'not_heard' => $notHeard]);
    }
}
