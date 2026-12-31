<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditLogger;
use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\AI\Actions\Drafts\ShowDrafts;
use App\Modules\AI\Actions\Transcript\ShowTalk;
use App\Modules\Calls\Support\ConsultStates;

/**
 * What the AI wrote about one consult, for the medical lead behind a written reason (plan-WP-20, routes of 20b). Every look is a line in
 * the access log of the patient and one with the reason in our own.
 */
final readonly class ShowAidsForOffice
{
    public const int REASON_LETTERS = 10;

    public function __construct(private ConsultStates $consults, private ShowDrafts $drafts, private ShowTalk $talk, private AuditLogger $audit) {}

    /** @return array{ai: array<string, mixed>, talk: array<string, mixed>} */
    public function handle(User $lead, string $consultId, string $reason, ListQuery $list): array
    {
        $consult = $this->consults->get($consultId);
        // Before anything is shown, and also when there is nothing: somebody looked.
        $this->consults->wasRead($consultId, AccessBasis::StaffPermission);
        $this->audit->audit('ai.aids_read', $lead, after: ['consult_id' => $consultId], reason: $reason);

        return ['ai' => $this->drafts->of($consult, true), 'talk' => $this->talk->of($consultId, $list)];
    }
}
