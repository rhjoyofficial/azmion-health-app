<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditLogger;
use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\AI\Actions\Drafts\ShowDrafts;
use App\Modules\AI\Actions\Transcript\ShowTalk;
use App\Modules\Calls\Contracts\OwnConsults;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Calls\Support\MayWatch;
use App\Modules\DoctorPortal\Support\WorkProblem;

/**
 * What the AI wrote about one consult, for the medical lead behind a written reason (plan-WP-20, routes of 20b). Every look is a line in
 * the access log of the patient and one with the reason in our own.
 *
 * Two walls (decision 24). Nobody opens a consult of their own side: that is asked before anything is read. And what was said in the call
 * is as sensitive as its recording, so the reason alone opens the drafts without the sentences they come from; the sentences and the whole
 * text open by the rule of the recording (MayWatch), with an open case that this reader works on. A refusal is written down too.
 */
final readonly class ShowAidsForOffice
{
    public const int REASON_LETTERS = 10;

    public function __construct(
        private OwnConsults $own,
        private MayWatch $may,
        private ConsultStates $consults,
        private ShowDrafts $drafts,
        private ShowTalk $talk,
        private AuditLogger $audit,
    ) {}

    /**
     * No transaction here: the line about a refusal has to stay.
     *
     * @param  CaseKind|null  $case  null: the drafts alone
     * @return array{ai: array<string, mixed>, talk: array<string, mixed>|null} talk null: no case was named
     *
     * @throws WorkProblem own_consult, case_unknown
     */
    public function handle(User $lead, string $consultId, string $reason, ?CaseKind $case, string $caseId, ListQuery $list): array
    {
        // Names the audit log keeps readable (AuditFieldClassifier): whoever checks a reader has to see by which case they came.
        $about = ['consult_id' => $consultId, ...($case === null ? [] : ['case_kind' => $case->value, 'case_id' => $caseId])];
        if ($this->own->isOwn($lead, $consultId)) {
            $this->refuse($lead, 'own_consult', 403, $about);
        }
        $consult = $this->consults->get($consultId);
        if ($case !== null && ! $this->may->opensTalk($lead, $consultId, $case, $caseId)) {
            $this->refuse($lead, 'case_unknown', 422, $about);
        }
        // Before anything is shown, and also when there is nothing: somebody looked.
        $this->consults->wasRead($consultId, AccessBasis::StaffPermission);
        $this->audit->audit('ai.aids_read', $lead, after: [...$about, 'has_talk' => $case !== null], reason: $reason);
        $ai = $this->drafts->of($consult, true);

        return $case === null ? ['ai' => self::withoutSentences($ai), 'talk' => null] : ['ai' => $ai, 'talk' => $this->talk->of($consultId, $list)];
    }

    /**
     * Written down without what they typed: it may say what they already know of the consult.
     *
     * @param  array<string, string>  $about
     */
    private function refuse(User $lead, string $why, int $status, array $about): never
    {
        $this->audit->audit('ai.aids_read_refused', $lead, after: [...$about, 'refusal_kind' => $why]);

        throw new WorkProblem($why, $status, $why === 'case_unknown' ? 'case_id' : 'form');
    }

    /**
     * @param  array{drafts: array<string, array<string, mixed>>, ...<string, mixed>}  $ai
     * @return array<string, mixed>
     */
    private static function withoutSentences(array $ai): array
    {
        foreach ($ai['drafts'] as $kind => $draft) {
            $ai['drafts'][$kind]['items'] = array_map(static fn (mixed $item): array => [...(array) $item, 'lines' => []], (array) $draft['items']);
        }

        return $ai;
    }
}
