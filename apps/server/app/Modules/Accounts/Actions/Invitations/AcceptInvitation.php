<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Invitations;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Notify\NotificationLink;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\Moves\OwnAccountWait;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\ReceivedInvitations;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The invitee accepts with the 6-digit code (plan-WP-08 decision 14). The signed-in number finds the invitation (else
 * 404), the ticks and versions are checked, then the code. A wrong code is counted and committed on its own before the
 * answer goes out, so a rolled-back request never gives a free try; the last one allowed ends the invitation. Then, in one
 * transaction: the target again under its lock, the invitation taken by one conditional UPDATE (two accepts: one wins),
 * and only after it the member row, so the limit counts the new member and no longer the invitation.
 */
final class AcceptInvitation
{
    public const string MEMBERSHIP = 'family_membership';

    public function __construct(
        private readonly ReceivedInvitations $received,
        private readonly Families $families,
        private readonly ConsentRows $consent,
        private readonly RecordConsent $record,
        private readonly PersonAccess $access,
        private readonly PersonGuard $guard,
        private readonly CaregiverLinks $links,
        private readonly SyncPatientSideRoles $roles,
        private readonly OwnAccountWait $moves,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'family_adult'|'caregiver'|null  $kind  the only kind this route takes; null: both
     * @param  string  $code  six Latin digits
     * @param  array<array-key, mixed>  $ticks
     * @param  array<array-key, mixed>  $versions
     * @param  string|null  $shownLocale  the language of the text that was ticked; null: the one of the request
     */
    public function handle(User $invitee, string $invitationId, #[SensitiveParameter] string $code, array $ticks, array $versions, ?string $kind = null, ?string $shownLocale = null): AccountInvitation
    {
        $invitation = $this->received->own($invitee, $invitationId);
        // An own-account move has no code and is no matter of this route (decision 38, AcceptOwnAccountMove).
        if ($invitation->kind === 'own_account' || ($kind !== null && $invitation->kind !== $kind)) {
            throw new NotFoundHttpException;
        }
        $this->assertOpen($invitation);
        if ($invitation->kind === 'family_adult') {
            $this->consent->assertTicked($this->consent->current(self::MEMBERSHIP), $ticks, $versions);
        }
        $this->checkCode($invitation->id, $code);

        return DB::transaction(function () use ($invitee, $invitation, $versions, $shownLocale): AccountInvitation {
            match ($invitation->kind) {
                'family_adult' => $this->joinFamily($invitee, $invitation, $versions, $shownLocale),
                default => $this->openLink($invitee, $invitation),
            };

            return $invitation->refresh();
        }, 2);
    }

    /** @param  array<array-key, mixed>  $versions */
    private function joinFamily(User $invitee, AccountInvitation $invitation, array $versions, ?string $shownLocale): void
    {
        $groupId = (string) $invitation->family_group_id;
        $this->families->lock($groupId);
        $person = $this->families->ownPerson($invitee);
        // The member row and the consent below need this person row, and openLink() of somebody who is let in to care for the
        // same person locks it before the user rows: so it comes before them here too (review RW8AF2, finding 2).
        Person::query()->whereKey($person->id)->lock('for key share')->firstOrFail();
        $inviter = $this->liveInviter($invitee, $invitation, $this->families->adultUserIds($groupId));
        // Only the holder lets an adult in, who then manages every dependant: one who has handed the family over or left it
        // does not any more. Asked under the group lock, as the send asks it.
        if (! $this->families->mayInviteAdults($inviter, $groupId)) {
            throw new AccountsProblem('invitation_ended', 409);
        }
        $live = FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at')->whereIn('member_role', ['holder', 'adult']);
        if ($live->where('person_id', $person->id)->exists()) {
            throw new AccountsProblem('already_member', 409);
        }
        // Again and held: a text published since the ticks were checked is not the one that was read.
        $membership = $this->consent->held($shownLocale, self::MEMBERSHIP)->firstOrFail();
        ConsentRows::assertVersion($membership, $versions);
        $this->take($invitee, $invitation);

        $now = $this->clock->now();
        $member = $this->families->mapped(fn (): FamilyMember => FamilyMember::query()->create([
            'family_group_id' => $groupId, 'person_id' => $person->id, 'member_role' => 'adult', 'relationship' => $invitation->relationship,
            'can_manage_dependants' => true, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]));
        $this->audit->audit('family_member.added', $member, after: ['member_role' => 'adult', 'relationship' => $invitation->relationship]);
        $this->record->handle($person->id, $membership, 'given', 'in_app_tick', 'family', $invitee);
        AccountNotices::sendAfterCommit($inviter, 'accounts.invitation_accepted', ['name' => $person->display_name], new NotificationLink('family_member', $member->id), $person->id);
        $this->families->syncRoles($groupId);
        // One more who may object to an own-account move that waits: they are told of it now, and their days begin.
        $this->moves->settleIn($groupId);
    }

    /**
     * The caregiver's side of decision 21: the link, its grants until the link's end date, the CG role, the notice that
     * names who came in. The managing side must still be one, with the permission the send asked (review RW8AF, F5): an
     * invitation does not outlive the right to send it.
     */
    private function openLink(User $caregiver, AccountInvitation $invitation): void
    {
        // Held, not only locked: a booking or a payment that waits here asks who acts for the person, also at REPEATABLE READ.
        $person = $this->guard->hold((string) $invitation->person_id);
        $own = $this->families->ownPerson($caregiver);
        $inviter = $this->liveInviter($caregiver, $invitation);
        if ($this->guard->basisOf($inviter, $person->id, Scope::Manage) === null) {
            throw new AccountsProblem('invitation_ended', 409);
        }
        if ($this->access->basis($caregiver, $person->id, Scope::Manage) !== null) {
            throw new AccountsProblem('already_manages', 409);
        }
        $this->links->expirePassed($person->id, $caregiver->id);
        $this->take($caregiver, $invitation);

        $now = $this->clock->now();
        try {
            $link = DB::transaction(fn (): CaregiverLink => CaregiverLink::query()->create([
                'person_id' => $person->id, 'caregiver_user_id' => $caregiver->id, 'status' => 'active', 'invited_by' => $inviter->id,
                'invite_code_hash' => bin2hex((string) $invitation->invite_code_hash), 'accepted_at' => $now, 'valid_until' => $invitation->link_valid_until,
                'created_at' => $now, 'updated_at' => $now,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new AccountsProblem('already_linked', 409);
        }
        // Only what is still on offer: a scope switched off since the invitation (recordings) opens nothing (review L4).
        $scopes = CaregiverLinks::ordered(array_intersect($invitation->scopes ?? [], $this->links->offered()));
        $this->audit->audit('caregiver_link.accepted', $link, after: ['person_id' => $person->id, 'caregiver_user_id' => $caregiver->id, 'scopes' => $scopes]);
        $this->record->carryToLink($invitation->id, $link);
        $this->links->open($inviter, $link, $scopes);
        foreach ($this->families->managersOf($person) as $manager) {
            AccountNotices::sendAfterCommit($manager, 'accounts.caregiver_link_active', ['caregiver' => $own->display_name, 'name' => $person->display_name],
                new NotificationLink('caregiver_link', (string) $link->id), $person->id);
        }
        $this->roles->handle($caregiver);
    }

    /**
     * The inviter, their account active and staying so until this commits. A lock ends what the account has sent
     * (EndSentInvitations); this is for the send that commits just after the lock did (review L14). Every
     * user row this accept will touch is locked here, once and in id order: both sides and, in a family, the adults whose
     * roles are synced at the end. Taking those later could deadlock with an accept in a second family of the same adults
     * (review RW8AF, F9).
     *
     * @param  list<string>  $also  user ids
     */
    private function liveInviter(User $invitee, AccountInvitation $invitation, array $also = []): User
    {
        $users = User::query()->whereKey([$invitee->id, $invitation->invited_by, ...$also])->orderBy('id')->lock('for no key update')->get();
        $inviter = $users->firstOrFail('id', $invitation->invited_by);

        return $inviter->status === 'active' ? $inviter : throw new AccountsProblem('invitation_ended', 409);
    }

    /** One conditional UPDATE: of two accepts, or an accept and a cancel, one wins. */
    private function take(User $invitee, AccountInvitation $invitation): void
    {
        $now = $this->clock->now();
        $taken = AccountInvitation::query()->whereKey($invitation->id)->where('status', 'pending')->where('expires_at', '>', $now)
            ->update(['status' => 'accepted', 'accepted_user_id' => $invitee->id, 'responded_at' => $now, 'updated_at' => $now]);
        if ($taken === 0) {
            throw new AccountsProblem('invitation_ended', 409);
        }
        $this->audit->audit('invitation.accepted', $invitation, before: ['status' => 'pending'], after: ['status' => 'accepted']);
    }

    private function assertOpen(AccountInvitation $invitation): void
    {
        $now = $this->clock->now();
        $linkOver = $invitation->link_valid_until !== null && $invitation->link_valid_until->lessThanOrEqualTo($now);
        if ($invitation->status !== 'pending' || $invitation->expires_at->lessThanOrEqualTo($now) || $linkOver) {
            throw new AccountsProblem('invitation_ended', 409);
        }
    }

    /** Commits its count before it throws (WP-07 R5); the row lock makes parallel guesses wait for each other. */
    private function checkCode(string $invitationId, #[SensitiveParameter] string $code): void
    {
        $refusal = DB::transaction(function () use ($invitationId, $code): ?AccountsProblem {
            $row = AccountInvitation::query()->whereKey($invitationId)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'pending') {
                return new AccountsProblem('invitation_ended', 409);
            }
            if (InviteCodeMac::matches($row->id, $code, $row->invite_code_hash)) {
                return null;
            }
            $tries = $row->code_attempts + 1;
            $left = $this->settings->int('otp.max_attempts') - $tries;
            $row->forceFill(['code_attempts' => $tries, 'updated_at' => $this->clock->now(), ...($left <= 0 ? ['status' => 'void'] : [])])->save();
            if ($left > 0) {
                return new AccountsProblem('invite_code_wrong', 422, 'code', ['left' => $left]);
            }
            $this->audit->audit('invitation.void', $row, before: ['status' => 'pending'], after: ['status' => 'void']);
            AccountNotices::sendAfterCommit(User::query()->findOrFail($row->invited_by), 'accounts.invitation_void', ['last3' => $row->phone_last3]);

            return new AccountsProblem('invitation_void', 409);
        }, 2);

        if ($refusal !== null) {
            throw $refusal;
        }
    }
}
