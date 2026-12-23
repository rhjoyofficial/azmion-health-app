<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Any manager of the child stops a move that waits, also one somebody else started (plan-WP-08 decision 38), at once and
 * without a step-up: keeping a record where it is must be easy. One conditional UPDATE, so of a cancel and an accept one wins.
 */
final class CancelOwnAccountMove
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $personId, string $invitationId): void
    {
        $this->guard->authorize($actor, $personId, Scope::Manage);
        $move = Str::isUuid($invitationId)
            ? AccountInvitation::query()->whereKey($invitationId)->where('kind', 'own_account')->where('person_id', $personId)->first()
            : null;
        $move ?? throw new NotFoundHttpException;

        DB::transaction(function () use ($move): void {
            $changed = AccountInvitation::query()->whereKey($move->id)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => $this->clock->now()]);
            if ($changed === 0) {
                throw new AccountsProblem('invitation_ended', 409);
            }
            $this->audit->audit('invitation.cancelled', $move, before: ['status' => 'pending'], after: ['status' => 'cancelled']);
        }, 2);
    }
}
