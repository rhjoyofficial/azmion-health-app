<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Drafts;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\TalkNow;
use App\Modules\AI\Support\TalkProgress;
use App\Modules\AI\Support\TalkText;
use App\Modules\AI\Support\Tries;
use App\Modules\AI\Work\ConsultDraftWork;
use App\Modules\Calls\Actions\HoldConsultById;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\WorkAccess;
use App\Modules\DoctorPortal\Support\WorkProblem;
use Illuminate\Support\Facades\DB;

/** The doctor wants one of the three drafts written anew (plan-WP-20 decision 20). The old one stays until the new one is there. */
final readonly class WriteAgain
{
    public function __construct(
        private WorkAccess $access,
        private HoldConsultById $hold,
        private TalkProgress $progress,
        private TalkText $text,
        private Tries $tries,
        private AskAi $ask,
        private AuditLogger $audit,
        private SettingsService $settings,
    ) {}

    /** @throws WorkProblem closed, draft_too_early, draft_running, draft_enough, draft_not_now */
    public function handle(User $doctor, string $consultId, AiKind $kind): void
    {
        DB::transaction(function () use ($doctor, $consultId, $kind): void {
            $this->access->record($doctor, $consultId);
            $this->hold->handle($consultId);
            if (in_array($this->access->record($doctor, $consultId)->status, ConsultFacts::OVER, true)) {
                throw new WorkProblem('closed');
            }
            if ($this->progress->of($consultId)->state !== TalkNow::HEARD || ! $this->text->isThere($consultId)) {
                throw new WorkProblem('draft_too_early');
            }
            if ($this->tries->isOpen($kind, $consultId, $consultId)) {
                throw new WorkProblem('draft_running');
            }
            if (AiJob::query()->where('consult_id', $consultId)->where('kind', $kind->value)->where('runs', '>', 0)->count() > $this->settings->int('ai.max_new_drafts')) {
                throw new WorkProblem('draft_enough');
            }
            $job = $this->ask->handle($kind, ConsultDraftWork::SWITCH, $consultId);
            if ($job === null || in_array($job->status, ['unavailable', 'switched_off'], true)) {
                throw new WorkProblem('draft_not_now');
            }
            $this->audit->audit('ai.draft_asked_again', $job, after: ['kind' => $kind->value]);
        }, 3);
    }
}
