<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\InvitationTexts;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Any manager of the child stops a move that waits, also one somebody else started (plan-WP-08 decision 38), at once and
 * without a step-up: keeping a record where it is must be easy. One conditional UPDATE, so of a cancel and an accept one wins.
 * The manager who started it is told when somebody else stopped it, and the young person when they had the text about it.
 */
final class CancelOwnAccountMove
{
    public const string NOTICE = 'accounts.own_account_move_stopped';

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly Families $families,
        private readonly InvitationTexts $texts,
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

        DB::transaction(function () use ($actor, $move): void {
            $changed = AccountInvitation::query()->whereKey($move->id)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => $this->clock->now()]);
            if ($changed === 0) {
                throw new AccountsProblem('invitation_ended', 409);
            }
            $this->audit->audit('invitation.cancelled', $move, before: ['status' => 'pending'], after: ['status' => 'cancelled']);
            $this->tellStarter($actor, $move);
            $this->texts->stoppedAfterCommit($move->id);
        }, 2);
    }

    /** Only while the starter still manages the child: whoever left the family reads no name of it any more. */
    private function tellStarter(User $actor, AccountInvitation $move): void
    {
        if ($move->invited_by === $actor->id) {
            return;
        }
        $child = Person::query()->findOrFail($move->person_id);
        foreach ($this->families->managersOf($child) as $manager) {
            if ($manager->id === $move->invited_by) {
                AccountNotices::sendAfterCommit($manager, self::NOTICE, ['name' => $child->display_name], personId: $child->id);
            }
        }
    }
}
