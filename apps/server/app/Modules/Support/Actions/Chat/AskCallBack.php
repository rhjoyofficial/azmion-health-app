<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Support\Actions\Tasks\OpenSupportTask;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Support\OpenHours;
use App\Modules\Support\Support\SupportProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** "Call me back" (plan-WP-15 decision 23): a conversation of its own kind with a task, due at the time the person chose. One at a time. */
final class AskCallBack
{
    public function __construct(private readonly OpenThread $threads, private readonly OpenSupportTask $tasks, private readonly OpenHours $hours) {}

    /**
     * @return bool a danger word was in the note
     *
     * @throws SupportProblem 422 the time is not one of ours; 409 one is waiting already
     */
    public function handle(User $writer, CarbonImmutable $at, ?string $note): bool
    {
        if (! $this->hours->mayCallAt($at)) {
            throw new SupportProblem('call_time', 422, 'at');
        }

        return DB::transaction(function () use ($writer, $at, $note): bool {
            [$thread, $isNew] = $this->threads->lock($writer, 'call_back', $at);
            if (! $isNew) {
                throw new SupportProblem('call_waits', 409, 'at');
            }
            if ($note !== null) {
                $this->threads->write($thread, $writer, $note);
            }
            $this->tasks->for(TaskKind::CallBack, new MessageAbout('support_thread', $thread->id), $thread->person_id, $at, userId: $writer->id);

            return array_key_exists('urgent_at', $thread->getChanges());
        }, 3);
    }
}
