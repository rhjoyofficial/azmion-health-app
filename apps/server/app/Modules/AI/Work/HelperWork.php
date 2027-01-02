<?php

declare(strict_types=1);

namespace App\Modules\AI\Work;

use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Contracts\SomebodyWaits;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Support\Helper\HelperReplies;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\AI\Support\Helper\TalkTasks;
use App\Modules\Booking\Support\VisitFacts;
use Illuminate\Support\Facades\DB;

/**
 * What the two tasks for a question to the helper have in common (plan-WP-21 decision 5). The subject is the line of the person. A talk that
 * is closed, or in which a danger has come meanwhile, takes no answer any more; every other end without an answer becomes "a doctor should
 * look at this". The AI gets age band, sex and the last lines: no name and nothing out of the record.
 */
abstract class HelperWork implements AiWork, SomebodyWaits
{
    private const int LINES = 6;

    public function __construct(protected readonly Talks $talks, protected readonly HelperReplies $replies, private readonly VisitFacts $people) {}

    public function subjectType(): string
    {
        return TalkTasks::SUBJECT;
    }

    public function about(string $subjectId): ?AiAbout
    {
        $talk = $this->talkOf($subjectId);

        return $talk === null || ! self::takesAnswers($talk) ? null : new AiAbout(personId: $talk->person_id);
    }

    public function hold(string $subjectId): void
    {
        $talkId = AiChatMessage::query()->whereKey($subjectId)->value('session_id');
        if ($talkId !== null) {
            $this->talks->hold($talkId);
        }
    }

    public function unanswered(string $subjectId, string $jobId): void
    {
        $talk = $this->talkOf($subjectId);
        $isAnswered = AiChatMessage::query()->where('role', 'assistant')->where('session_id', $talk?->id)
            ->whereIn('ai_job_id', DB::table('ai_jobs')->where('subject_type', TalkTasks::SUBJECT)->where('subject_id', $subjectId)->select('id'))->exists();
        if ($talk !== null && self::takesAnswers($talk) && ! $isAnswered) {
            $this->replies->beyondNormal($talk, $jobId);
        }
    }

    protected function talkOf(string $lineId): ?AiChatSession
    {
        return AiChatSession::query()->whereIn('id', AiChatMessage::query()->whereKey($lineId)->select('session_id'))->first();
    }

    /** @return array{person: array{age_band: string, sex: string}, lines: list<array{n: int, by: string, text: string}>} lines never change, so the same question gives the same values */
    protected function asked(string $lineId): array
    {
        $line = AiChatMessage::query()->findOrFail($lineId);
        $lines = AiChatMessage::query()->where('session_id', $line->session_id)->whereIn('role', ['user', 'assistant'])->where('sent_at', '<=', $line->sent_at)
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LINES)->get()->reverse()->values();

        return [
            'person' => $this->people->person((string) $this->talkOf($lineId)?->person_id, $line->sent_at),
            'lines' => array_values($lines->map(static fn (AiChatMessage $one, int $at): array => [
                'n' => $at + 1, 'by' => $one->role === 'user' ? 'person' : 'helper', 'text' => $one->body_enc,
            ])->all()),
        ];
    }

    private static function takesAnswers(AiChatSession $talk): bool
    {
        return $talk->closed_at === null && $talk->highest_triage !== Talks::DANGER;
    }
}
