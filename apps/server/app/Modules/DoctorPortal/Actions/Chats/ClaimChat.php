<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Chats;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\DoctorOfOwnSide;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\DoctorPortal\Support\InboxChats;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\DoctorPortal\Support\WorkProblem;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A doctor on duty takes a chat that waits (plan-WP-19 decision 24). One of two is first; the other reads that somebody has it. */
final readonly class ClaimChat
{
    public function __construct(private DutyPost $post, private DoctorOfOwnSide $side, private AuditLogger $audit, private Clock $clock) {}

    /** @throws WorkProblem chat_taken, chat_own_side */
    public function handle(User $user, string $chatId): void
    {
        Gate::forUser($user)->authorize(WorkPermissions::CHAT_CLAIM);
        $doctorId = ApprovedDoctor::idOf($user);
        $seat = $doctorId === null ? null : $this->post->of($doctorId);
        if ($doctorId === null || $seat === null) {
            throw new NotFoundHttpException;
        }
        DB::transaction(function () use ($doctorId, $seat, $chatId): void {
            $chat = InboxChats::hold($chatId);
            // A second press on the own chat is no error.
            if ($chat->status === 'assigned' && $chat->assigned_doctor_id === $doctorId) {
                return;
            }
            if ($chat->status !== 'waiting') {
                throw new WorkProblem('chat_taken');
            }
            if ($this->side->is($doctorId, $chat->person_id)) {
                throw new WorkProblem('chat_own_side');
            }
            $now = $this->clock->now();
            $chat->update(['status' => 'assigned', 'assigned_doctor_id' => $doctorId, 'assigned_at' => $now, 'claimed_shift_id' => $seat['shiftId'], 'release_reason' => null]);
            $this->audit->audit('doctor_chat.claimed', $chat, after: ['assigned_doctor_id' => $doctorId, 'claimed_shift_id' => $seat['shiftId']]);
        }, 3);
    }
}
