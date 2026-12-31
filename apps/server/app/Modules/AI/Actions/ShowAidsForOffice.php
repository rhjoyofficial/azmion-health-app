<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditLogger;
use App\Core\Http\ListQuery;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\AI\Actions\Drafts\ShowDrafts;
use App\Modules\AI\Actions\Transcript\ShowTalk;
use App\Modules\Calls\Contracts\OwnConsults;
use App\Modules\Calls\Contracts\RecordingBasis;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Calls\Support\OpenPiece;
use App\Modules\DoctorPortal\Support\WorkProblem;
use Illuminate\Support\Facades\DB;

/**
 * What the AI wrote about one consult, for the medical lead behind a written reason (plan-WP-20, routes of 20b). Every look is a line in
 * the access log of the patient and one with the reason in our own.
 *
 * Two walls (decision 24). Nobody opens a consult of their own side: that is asked before anything is read, and the refusal is written
 * down. And what was said in the call is as sensitive as its recording, so the reason alone opens the drafts without the sentences they
 * come from; the sentences and the whole text open only while a request for the recording is delivered, which took two other people and
 * ends by itself (plan-WP-16 decision 36).
 */
final readonly class ShowAidsForOffice
{
    public const int REASON_LETTERS = 10;

    public function __construct(
        private OwnConsults $own,
        private RecordingBasis $requests,
        private ConsultStates $consults,
        private ShowDrafts $drafts,
        private ShowTalk $talk,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * No transaction here: the line about a refusal has to stay.
     *
     * @return array{ai: array<string, mixed>, talk: array<string, mixed>|null} talk null: nobody has approved it
     *
     * @throws WorkProblem own_consult
     */
    public function handle(User $lead, string $consultId, string $reason, ListQuery $list): array
    {
        if ($this->own->isOwn($lead, $consultId)) {
            // Without what they typed: it may say what they already know of the consult.
            $this->audit->audit('ai.aids_read_refused', $lead, after: ['consult_id' => $consultId, 'why' => 'own_consult']);

            throw new WorkProblem('own_consult', 403);
        }
        $consult = $this->consults->get($consultId);
        $withTalk = $this->mayReadTalk($consultId);
        // Before anything is shown, and also when there is nothing: somebody looked.
        $this->consults->wasRead($consultId, AccessBasis::StaffPermission);
        $this->audit->audit('ai.aids_read', $lead, after: ['consult_id' => $consultId, 'with_talk' => $withTalk], reason: $reason);
        $ai = $this->drafts->of($consult, true);

        return ['ai' => $withTalk ? $ai : self::withoutSentences($ai), 'talk' => $withTalk ? $this->talk->of($consultId, $list) : null];
    }

    private function mayReadTalk(string $consultId): bool
    {
        $recordingId = DB::table('recordings')->where('consult_id', $consultId)->value('id');

        return is_string($recordingId) && ! OpenPiece::isShutByPatient($consultId)
            && $this->requests->deliveredTo($recordingId)?->until->greaterThan($this->clock->now()) === true;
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
