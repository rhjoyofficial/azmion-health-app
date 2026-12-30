<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Chats;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Support\InboxChats;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\DoctorPortal\Support\WorkProblem;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A chat without an answer goes back to those that wait (plan-WP-19 decision 24): by its doctor, by the supervisor of the shift with a
 * reason, or by itself when the shift is over. It keeps its place, because the hour of the answer stays the same.
 */
final readonly class GiveBackChat
{
    public function __construct(private DutyPost $post, private AuditLogger $audit, private Clock $clock) {}

    /** @throws WorkProblem chat_answered */
    public function byDoctor(User $user, string $chatId, ?string $reason): void
    {
        Gate::forUser($user)->authorize(WorkPermissions::CHAT_ANSWER);
        $doctorId = ApprovedDoctor::idOf($user) ?? throw new NotFoundHttpException;
        DB::transaction(function () use ($doctorId, $chatId, $reason): void {
            $chat = InboxChats::hold($chatId);
            if ($chat->assigned_doctor_id !== $doctorId) {
                throw new NotFoundHttpException;
            }
            $this->back($chat, 'doctor', $reason);
        }, 3);
    }

    /** @throws WorkProblem chat_answered */
    public function bySupervisor(User $user, string $chatId, string $reason): void
    {
        $seat = $this->post->of($this->post->supervising($user));
        DB::transaction(function () use ($seat, $chatId, $reason): void {
            $chat = InboxChats::hold($chatId);
            if ($seat === null || $chat->claimed_shift_id !== $seat['shiftId']) {
                throw new NotFoundHttpException;
            }
            $this->back($chat, 'supervisor', $reason);
        }, 3);
    }

    /** @return int how many went back because their shift is over */
    public function ofEndedShifts(): int
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $ids = InboxChats::query()->where('status', 'assigned')->whereIn('claimed_shift_id', DB::table('duty_shifts')->select('id')
            ->where(fn ($shift) => $shift->where('ends_at', '<=', $now)->orWhere('status', 'cancelled')))->orderBy('sla_due_at')->limit(200)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$count): void {
                $chat = InboxChats::hold((string) $id);
                // Answered or given back in the meantime.
                if ($chat->status === 'assigned') {
                    $this->back($chat, 'shift_over', null);
                    $count++;
                }
            }, 3);
        }

        return $count;
    }

    private function back(DoctorChat $chat, string $by, ?string $reason): void
    {
        if ($chat->status !== 'assigned') {
            throw new WorkProblem('chat_answered');
        }
        $before = ['assigned_doctor_id' => $chat->assigned_doctor_id, 'claimed_shift_id' => $chat->claimed_shift_id];
        $chat->update(['status' => 'waiting', 'assigned_doctor_id' => null, 'assigned_at' => null, 'claimed_shift_id' => null, 'release_reason' => $reason]);
        // Not the reason: it may name an illness.
        $this->audit->audit('doctor_chat.given_back', $chat, before: $before, after: ['given_back_by' => $by]);
    }
}
