<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\AI\Support\Helper\TalkTasks;
use App\Modules\Booking\Actions\Danger\LeaveEmergency;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** "End", or "This is not what I meant" below a warning: the person says that there is no emergency, and that is written down. */
final readonly class EndTalk
{
    public function __construct(private Talks $talks, private TalkTasks $tasks, private LeaveEmergency $leave) {}

    public function handle(User $user, string $talkId, bool $isNotMeant = false): void
    {
        $talk = $this->talks->mine($user, $talkId);
        DB::transaction(function () use ($user, $talk, $isNotMeant): void {
            $talk = $this->talks->hold($talk->id);
            if ($talk->closed_at !== null) {
                return;
            }
            $this->tasks->stop($talk);
            $talk->update(['closed_at' => $this->talks->next($talk)]);
            if ($isNotMeant && $talk->highest_triage === Talks::DANGER) {
                $this->leaveAll($user, $talk->id, $talk->person_id);
            }
        }, 3);
    }

    private function leaveAll(User $user, string $talkId, string $personId): void
    {
        foreach (AiChatMessage::query()->where('session_id', $talkId)->whereNotNull('danger_check_id')->distinct()->orderBy('danger_check_id')->pluck('danger_check_id') as $checkId) {
            try {
                $this->leave->handle($user, $personId, (string) $checkId);
            } catch (NotFoundHttpException) {
                // Somebody who may act for the person but not book for them: the talk ends, the check stays as it is.
            }
        }
    }
}
