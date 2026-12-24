<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Invitations;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The inviting side takes an invitation back (plan-WP-08 decision 14): the holder of the group, or whoever manages the
 * cared-for person, also when someone else of that side sent it. No step-up: it only narrows. The row is found through its
 * group or person, else 404 (decision 40).
 */
final class CancelInvitation
{
    public function __construct(
        private readonly Families $families,
        private readonly PersonAccess $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function family(User $actor, string $groupId, string $invitationId): void
    {
        $this->families->holder($actor, $groupId);
        $this->cancel('family_adult', 'family_group_id', $groupId, $invitationId);
    }

    public function caregiver(User $actor, string $personId, string $invitationId): void
    {
        $this->access->authorize($actor, $personId, Scope::Manage);
        $this->cancel('caregiver', 'person_id', $personId, $invitationId);
    }

    private function cancel(string $kind, string $column, string $target, string $invitationId): void
    {
        $row = Str::isUuid($invitationId) ? AccountInvitation::query()->whereKey($invitationId)->where('kind', $kind)->where($column, $target)->first() : null;
        $row ?? throw new NotFoundHttpException;

        DB::transaction(function () use ($row): void {
            $now = $this->clock->now();
            if (AccountInvitation::query()->whereKey($row->id)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => $now]) === 0) {
                throw new AccountsProblem('invitation_ended', 409);
            }
            $this->audit->audit('invitation.cancelled', $row, before: ['status' => 'pending'], after: ['status' => 'cancelled']);
        }, 2);
    }
}
