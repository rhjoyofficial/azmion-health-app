<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Chats;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\DoctorPortal\Events\DoctorChatAnswered;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Support\InboxChats;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\DoctorPortal\Support\WorkProblem;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\BookedWith;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The answer of the doctor who has the chat, with name and BMDC number as they are now (BMDC 7.4). Once sent, it is never changed; a second one may follow while the chat is open. */
final readonly class AnswerChat
{
    public function __construct(private BookedWith $doctors, private AuditLogger $audit, private Clock $clock) {}

    /** @throws WorkProblem chat_over */
    public function handle(User $user, string $chatId, string $text): void
    {
        Gate::forUser($user)->authorize(WorkPermissions::CHAT_ANSWER);
        $doctorId = ApprovedDoctor::idOf($user) ?? throw new NotFoundHttpException;
        DB::transaction(function () use ($user, $doctorId, $chatId, $text): void {
            $chat = InboxChats::hold($chatId);
            if ($chat->assigned_doctor_id !== $doctorId) {
                throw new NotFoundHttpException;
            }
            if (! in_array($chat->status, ['assigned', 'answered'], true)) {
                throw new WorkProblem('chat_over');
            }
            $doctor = $this->doctors->introduced($doctorId) ?? throw new NotFoundHttpException;
            $now = $this->clock->now();
            DoctorChatMessage::query()->create(['chat_id' => $chat->id, 'sender_side' => 'doctor', 'sender_user_id' => $user->id, 'doctor_name_snapshot' => $doctor['name'],
                'bmdc_snapshot' => $doctor['bmdcNumber'], 'body_enc' => $text, 'sent_at' => $now, 'created_at' => $now]);
            $chat->update(['status' => 'answered', 'answered_at' => $chat->answered_at ?? $now]);
            $this->audit->audit('doctor_chat.answered', $chat, after: ['status' => 'answered']);
            DoctorChatAnswered::dispatch($chat->id, $chat->person_id);
        }, 3);
    }
}
