<?php

declare(strict_types=1);

namespace App\Modules\AI\Work;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiInputs;
use App\Modules\AI\Contracts\UnreadableAnswer;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\AnswerForm;
use App\Modules\AI\Support\Helper\DangerInTalk;
use App\Modules\AI\Support\Helper\HelperReplies;
use App\Modules\AI\Support\Helper\MedicineTexts;
use App\Modules\AI\Support\Helper\Refusal;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\Booking\Support\VisitFacts;

/** How urgent is a question (FR-AIP-05)? One word. It can make the matter more urgent and never less: the words of a danger were read before. */
final class TriageWork extends HelperWork
{
    public const string SWITCH = 'helper.triage';

    public function __construct(
        Talks $talks,
        HelperReplies $replies,
        VisitFacts $people,
        private readonly DangerInTalk $danger,
        private readonly MedicineTexts $medicines,
        private readonly AskAi $ask,
        private readonly SettingsService $settings,
    ) {
        parent::__construct($talks, $replies, $people);
    }

    public function kind(): AiKind
    {
        return AiKind::Triage;
    }

    public function promptVersion(): string
    {
        return 'triage-1';
    }

    public function inputs(string $subjectId, AiAbout $about): AiInputs
    {
        return new AiInputs($this->asked($subjectId), HelperReplies::language((string) $this->talkOf($subjectId)?->user_id));
    }

    public function store(AiJob $job, AiAbout $about, array $result): void
    {
        $talk = $this->talkOf((string) $job->subject_id);
        if ($talk === null || array_keys($result) !== ['level']) {
            throw new UnreadableAnswer('level');
        }
        match (AnswerForm::word($result, 'level', ['normal', 'beyond_normal', Talks::DANGER])) {
            Talks::DANGER => $this->warn($talk, $job->id),
            'beyond_normal' => $this->replies->beyondNormal($talk, $job->id),
            default => $this->answer($talk, $job),
        };
    }

    private function warn(AiChatSession $talk, string $jobId): void
    {
        $this->replies->danger($talk, $this->danger->keep(User::query()->findOrFail($talk->user_id), $talk, null), $jobId);
    }

    /** An ordinary question: now the approved text for it is looked for. */
    private function answer(AiChatSession $talk, AiJob $job): void
    {
        if ($this->settings->fresh(TopicWork::SWITCH) !== true) {
            $this->replies->refused($talk, Refusal::SwitchOff, $job->id);

            return;
        }
        // Found when the question was sent: nobody reads a prescription in here.
        $named = AiChatMessage::query()->whereKey($job->subject_id)->value('prescription_item_id');
        if ($named !== null && $this->medicines->isOn()) {
            $this->replies->whichMedicine($talk, $job->id, $named);

            return;
        }
        $next = $this->ask->handle(AiKind::PatientChatAnswer, TopicWork::SWITCH, (string) $job->subject_id);
        if ($next === null || ! in_array($next->status, ['queued', 'running'], true)) {
            $this->replies->beyondNormal($talk, $next->id ?? $job->id);
        }
    }
}
