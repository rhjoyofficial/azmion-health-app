<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Invitations;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ReceivedInvitations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The invitee says no (plan-WP-08 decision 14); no code is asked. The inviter hears it with the last three digits they
 * typed, never the name of whoever holds that number: a wrong number stays a stranger.
 */
final class DeclineInvitation
{
    public function __construct(
        private readonly ReceivedInvitations $received,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  'family_adult'|'caregiver'|null  $kind  the only kind this route takes; null: both */
    public function handle(User $invitee, string $invitationId, ?string $kind = null): void
    {
        $invitation = $this->received->own($invitee, $invitationId);
        if ($kind !== null && $invitation->kind !== $kind) {
            throw new NotFoundHttpException;
        }

        DB::transaction(function () use ($invitation): void {
            $now = $this->clock->now();
            $done = AccountInvitation::query()->whereKey($invitation->id)->where('status', 'pending')->where('expires_at', '>', $now)
                ->update(['status' => 'declined', 'responded_at' => $now, 'updated_at' => $now]);
            if ($done === 0) {
                throw new AccountsProblem('invitation_ended', 409);
            }
            $this->audit->audit('invitation.declined', $invitation, before: ['status' => 'pending'], after: ['status' => 'declined']);
            AccountNotices::sendAfterCommit(User::query()->findOrFail($invitation->invited_by), 'accounts.invitation_declined', ['last3' => $invitation->phone_last3]);
        }, 2);
    }
}
