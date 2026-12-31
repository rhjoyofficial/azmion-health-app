<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Models\User;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\DoctorPortal\Events\DoctorChatAnswered;
use Illuminate\Support\Facades\DB;

/** "A doctor has answered you", to whoever may act for the person (plan-WP-21 decision 16). No word of the question or of the answer. */
final readonly class ChatNotices
{
    public const string ANSWERED = 'chat.answered';

    public function __construct(private Notifier $notifier, private PersonSide $side) {}

    public function handle(DoctorChatAnswered $event): void
    {
        // Each answer has its own notice, the same answer never two.
        $which = (string) DB::table('doctor_chat_messages')->where('chat_id', $event->chatId)->where('sender_side', 'doctor')->orderByDesc('sent_at')->value('id');
        foreach (User::query()->whereIn('id', $this->side->userIds($event->personId, Scope::ActFor))->orderBy('id')->get() as $user) {
            BesideTheChange::write(fn () => $this->notifier->notify($user, self::ANSWERED, [], new NotificationLink('doctor_chat', $event->chatId), $event->personId,
                once: implode(':', [self::ANSWERED, $which, $user->id]), about: new MessageAbout('doctor_chat', $event->chatId)));
        }
    }
}
