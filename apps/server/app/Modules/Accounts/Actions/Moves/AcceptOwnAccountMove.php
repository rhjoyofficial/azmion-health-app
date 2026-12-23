<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Accounts\Actions\RecordConsentTicks;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\LostRequests;
use App\Modules\Accounts\Support\Moves\FamilyAccessEnd;
use App\Modules\Accounts\Support\Moves\MergedProfile;
use App\Modules\Accounts\Support\Moves\OwnAccountRefusals;
use App\Modules\Accounts\Support\Moves\OwnAccountWait;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The young person takes over their own record (plan-WP-08 decision 38), signed in with the number the family typed and with
 * their own consent ticks. In one transaction the login leaves the profile of the sign-up, which becomes a tombstone, and
 * comes to the record of the child, whose dependant row ends; everything the family had opened on it ends too. Nothing
 * else of the sign-up profile moves, so it must be empty: OwnAccountRefusals says when it is not, and then nothing changes,
 * the invitation stays, and the managers hear once that it did not work.
 *
 * Lock order: the family, the child, the profile of the sign-up, the logins in id order, the links and grants, the requests,
 * the invitation last (one conditional UPDATE: of an accept and a cancel one wins). Everything is asked under them.
 */
final class AcceptOwnAccountMove
{
    public const array TEXTS = ['signup_required', 'signup_optional'];

    public const string REFUSED = 'accounts.own_account_move_refused';

    public function __construct(
        private readonly ConsentRows $texts,
        private readonly RecordConsentTicks $consent,
        private readonly DataRequests $requests,
        private readonly LostRequests $lost,
        private readonly Families $families,
        private readonly PersonGuard $guard,
        private readonly OwnAccountRefusals $refusals,
        private readonly OwnAccountWait $wait,
        private readonly FamilyAccessEnd $access,
        private readonly MergedProfile $merged,
        private readonly SecondStepLock $logins,
        private readonly StillSignedIn $signedIn,
        private readonly AuditContext $context,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<string, bool>  $ticks
     * @param  array<string, int>  $versions
     */
    public function handle(User $youngPerson, string $invitationId, array $ticks, array $versions, string $shownLocale): void
    {
        $move = $this->find($youngPerson, $invitationId);
        $this->assertOpen($move);
        // Both texts, for without the optional one the parent's yes to offers would stay as the young person's.
        $this->texts->assertTicked($this->texts->current(...self::TEXTS), $ticks, $versions);

        // A refusal is written down and committed before it is thrown; so are the notices to a manager who is new here.
        $problem = DB::transaction(fn (): ?AccountsProblem => $this->move($youngPerson, $move->id, $ticks, $versions, $shownLocale), 2);
        if ($problem !== null) {
            throw $problem;
        }
    }

    /**
     * @param  array<string, bool>  $ticks
     * @param  array<string, int>  $versions
     */
    private function move(User $young, string $moveId, array $ticks, array $versions, string $shownLocale): ?AccountsProblem
    {
        $move = AccountInvitation::query()->findOrFail($moveId);
        $child = $this->requests->lockPerson((string) $move->person_id);
        $signUp = $this->families->ownPerson($young);
        $this->requests->lockPerson($signUp->id);
        // A full row lock too: a row that is being written about the sign-up profile (an identity number, a file) waits for this,
        // or this waits for it and sees it below. A no-op UPDATE alone lets a foreign-key check pass.
        $signUp = Person::query()->whereKey($signUp->id)->lockForUpdate()->firstOrFail();
        $starter = User::query()->findOrFail($move->invited_by);
        $caregivers = $this->access->caregiversOf($child->id);
        $adults = $this->families->adultUserIds((string) $move->family_group_id);
        $users = array_unique([$young->id, $starter->id, ...$adults, ...$caregivers]);
        sort($users);
        foreach ($users as $userId) {
            $this->logins->lockUser($userId);
        }
        $this->signedIn->assert($young->id);
        $move->refresh();
        $starter->refresh();
        if ($signUp->user_id !== $young->id) {
            // Another move of the same login was quicker: that profile is a tombstone now.
            return $this->refuse($move, $child, 'login_not_empty');
        }

        $this->assertOpen($move);
        if ($starter->status !== 'active' || ! OwnAccountRefusals::isDependantOf($child, (string) $move->family_group_id)
            || $this->guard->basisOf($starter, $child->id, Scope::Manage) === null || ! Gate::forUser($starter)->allows(AccountPermissions::DEPENDANTS)) {
            throw new AccountsProblem('invitation_ended', 409);
        }
        $from = $this->wait->settle($move);
        if ($from !== null) {
            return new AccountsProblem('own_account_wait', 409, values: ['date' => DateFormat::date($from)]);
        }
        $reason = $this->refusals->ofAccept($move, $child, $signUp, $young, Person::query()->where('user_id', $starter->id)->firstOrFail());
        if ($reason !== null) {
            return $this->refuse($move, $child, $reason);
        }

        $managers = $this->families->managersOf($child);
        $this->handOver($young, $move, $child, $signUp, User::query()->whereKey($caregivers)->orderBy('id')->get()->all());
        $this->consent->handle($young, $child->id, $ticks, $versions, $shownLocale, 'signup', $this->context->deviceSessionId());
        // What a manager had asked for the child ends with their right to ask; an export that ran is stopped with it.
        $this->lost->closeAbout($child->id);
        $this->take($move, $young, $signUp);
        foreach ($managers as $manager) {
            AccountNotices::sendAfterCommit($manager, 'accounts.own_account_move_done', ['name' => $child->display_name], personId: $child->id);
        }

        return null;
    }

    /** @param  array<array-key, User>  $caregivers */
    private function handOver(User $young, AccountInvitation $move, Person $child, Person $signUp, array $caregivers): void
    {
        $now = $this->clock->now();
        $this->merged->leave($signUp, $move);
        $row = FamilyMember::query()->where('person_id', $child->id)->where('member_role', 'dependant')->whereNull('left_at')->lockForUpdate()->firstOrFail();
        // The same moment in both: it is how the offer to stay finds the family that was left (StayOffer).
        $child->forceFill(['user_id' => $young->id, 'own_account_moved_at' => $now, 'updated_at' => $now])->save();
        $row->forceFill(['left_at' => $now, 'updated_at' => $now])->save();
        $this->access->end($young, $child, array_values($caregivers));
        $this->families->syncRoles((string) $move->family_group_id, $young, ...$caregivers);
    }

    private function take(AccountInvitation $move, User $young, Person $signUp): void
    {
        $now = $this->clock->now();
        $taken = AccountInvitation::query()->whereKey($move->id)->where('status', 'pending')->where('expires_at', '>', $now)
            ->update(['status' => 'accepted', 'accepted_user_id' => $young->id, 'responded_at' => $now, 'updated_at' => $now]);
        if ($taken === 0) {
            throw new AccountsProblem('invitation_ended', 409);
        }
        $this->audit->audit('own_account_move.done', $move, before: ['status' => 'pending'], after: [
            'status' => 'accepted', 'person_id' => $move->person_id, 'user_id' => $young->id, 'merged_person_id' => $signUp->id,
        ]);
    }

    /** Nothing was changed. The managers hear it once for this invitation, without the reason: they can ask the young person. */
    private function refuse(AccountInvitation $move, Person $child, string $reason): AccountsProblem
    {
        $this->audit->audit('own_account_move.refused', $move, reason: $reason);
        $known = DB::table('notifications')->where('template_key', self::REFUSED)->where('person_id', $child->id)
            ->where('created_at', '>=', $move->created_at->format('Y-m-d H:i:s.uP'))->exists();
        foreach ($known ? [] : $this->families->managersOf($child) as $manager) {
            AccountNotices::sendAfterCommit($manager, self::REFUSED, ['name' => $child->display_name], personId: $child->id);
        }

        return new AccountsProblem('own_account_move_refused', 409);
    }

    private function find(User $young, string $invitationId): AccountInvitation
    {
        $move = Str::isUuid($invitationId)
            ? AccountInvitation::query()->whereKey($invitationId)->where('kind', 'own_account')->where('phone_hash', Bytea::literal((string) $young->phone_hash))->first()
            : null;

        return $move ?? throw new NotFoundHttpException;
    }

    private function assertOpen(AccountInvitation $move): void
    {
        if ($move->status !== 'pending' || $move->expires_at->lessThanOrEqualTo($this->clock->now())) {
            throw new AccountsProblem('invitation_ended', 409);
        }
    }
}
