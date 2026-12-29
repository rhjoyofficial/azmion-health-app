<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Notify\MessageAbout;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Messages\ThreadStillSays;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\OurLinks;
use App\Modules\Support\Support\OwnSide;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * Our answer in a conversation (plan-WP-15 decision 21). Whoever answers has read it, so a danger word that
 * the page showed counts as seen; while a newer one waits, nothing is sent. The person hears of it once, however many lines we write, until they write again.
 */
final class AnswerThread
{
    public function __construct(private readonly Notifier $notifier, private readonly SeeAlarm $seen, private readonly Clock $clock, private readonly OwnSide $sides) {}

    /**
     * @param  string|null  $shown  SeeAlarm::stateOf() as the page had it
     *
     * @throws SupportProblem
     */
    public function handle(User $staff, string $threadId, string $body, ?string $shown): void
    {
        $this->sides->refuseThread($staff, $threadId);
        OurLinks::check($body);
        DB::transaction(function () use ($staff, $threadId, $body, $shown): void {
            $thread = SupportThread::query()->whereKey($threadId)->lockForUpdate()->firstOrFail();
            if ($thread->status === 'closed') {
                throw new SupportProblem('thread_closed', 409, 'body');
            }
            $this->seen->mark($staff, $thread, $shown);
            $now = $this->clock->now();
            $asked = $thread->messages()->where('sender_side', 'user')->orderByDesc('sent_at')->orderByDesc('id')->value('id') ?? $thread->id;
            $thread->messages()->create(['sender_user_id' => $staff->id, 'sender_side' => 'staff', 'body_enc' => $body, 'sent_at' => $now, 'created_at' => $now]);
            $thread->update([
                'status' => 'waiting_user', 'last_message_at' => $now, 'last_side' => 'staff',
                'first_reply_at' => $thread->first_reply_at ?? $now, 'assigned_to' => $thread->assigned_to ?? $staff->id,
            ]);
            $this->notifier->notify($thread->user()->firstOrFail(), ThreadStillSays::ANSWERED, [], new NotificationLink('support_thread', $thread->id),
                once: ThreadStillSays::ANSWERED.":{$thread->id}:{$asked}", about: new MessageAbout('support_thread', $thread->id));
        }, 3);
    }
}
