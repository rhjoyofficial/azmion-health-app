<?php

declare(strict_types=1);

namespace App\Modules\AI\Work;

use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiInputs;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\AnswerForm;
use App\Modules\AI\Support\Drafts;
use App\Modules\AI\Support\VisitReader;
use App\Modules\Calls\Support\ConsultFacts;

/**
 * The brief before the consult: up to eight lines, each with its source (plan-WP-20 decisions 11 to 13, FR-AID-01). There is no section
 * for a diagnosis or for advice. A source the AI made up is no source: the line then carries that mark. The subject is the consult.
 */
final class BriefWork implements AiWork
{
    public const string DRAFT = 'pre_visit_brief';

    public const string SWITCH = 'doctor.brief';

    public const array SECTIONS = ['complaint', 'since', 'danger', 'medicines', 'allergies', 'past', 'other', 'not_answered'];

    private const int MOST_LINES = 8;

    private const int LONGEST = 500;

    public function __construct(private readonly ConsultFacts $consults, private readonly VisitReader $reader, private readonly Drafts $drafts) {}

    public function kind(): AiKind
    {
        return AiKind::PreVisitBrief;
    }

    public function subjectType(): string
    {
        return 'consult';
    }

    public function promptVersion(): string
    {
        return 'brief-1';
    }

    public function about(string $subjectId): ?AiAbout
    {
        $bookingId = $this->consults->bookingOf($subjectId);

        return $bookingId === null ? null : $this->reader->about($bookingId);
    }

    public function inputs(string $subjectId, AiAbout $about): ?AiInputs
    {
        $language = $this->reader->language($about);
        $bookingId = (string) $this->consults->bookingOf($subjectId);
        $sources = $this->reader->sources($bookingId, $subjectId, $language);
        if ($sources === []) {
            return null;
        }

        return new AiInputs(['person' => $this->reader->person($bookingId), 'sources' => array_map(static fn (array $source, int $place): array => [
            'ref' => 's'.($place + 1), 'type' => $source['type'], 'label' => $source['label'], 'text' => $source['text'],
        ], $sources, array_keys($sources))], $language);
    }

    public function store(AiJob $job, AiAbout $about, array $result): void
    {
        $consultId = (string) $job->subject_id;
        $sources = $this->reader->sources((string) $this->consults->bookingOf($consultId), $consultId, $this->reader->language($about));
        $byRef = [];
        foreach ($sources as $place => $source) {
            $byRef['s'.($place + 1)] = ['type' => $source['type'], 'id' => $source['id'], 'key' => $source['key']];
        }
        $lines = array_map(static fn (array $row): array => [
            'section' => AnswerForm::word($row, 'section', self::SECTIONS), 'text' => AnswerForm::text($row, 'text', self::LONGEST),
            'sure' => AnswerForm::number($row, 'confidence_bp', 10000),
            'sources' => array_values(array_intersect_key($byRef, array_flip(AnswerForm::names($row, 'source_refs')))),
        ], AnswerForm::rows($result, 'lines', self::MOST_LINES, ['section', 'text', 'source_refs', 'confidence_bp']));
        $this->drafts->keep($job, $about, self::DRAFT, VisitReader::hash($sources), $lines);
    }
}
