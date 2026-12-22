<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Invitations;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\ReceivedInvitations;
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
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'family_adult'|'caregiver'|null  $kind  the only kind this route takes; null: both
     * @param  string  $code  six Latin digits
     * @param  array<array-key, mixed>  $ticks
     * @param  array<array-key, mixed>  $versions
     */
    public function handle(User $invitee, string $invitationId, #[SensitiveParameter] string $code, array $ticks, array $versions, ?string $kind = null): AccountInvitation
    {
        $invitation = $this->received->own($invitee, $invitationId);
        if ($kind !== null && $invitation->kind !== $kind) {
            throw new NotFoundHttpException;
        }
        $this->assertOpen($invitation);
        if ($invitation->kind === 'family_adult') {
            $this->consent->assertTicked($this->consent->current(self::MEMBERSHIP), $ticks, $versions);
        }
        $this->checkCode($invitation->id, $code);

        return DB::transaction(function () use ($invitee, $invitation): AccountInvitation {
            match ($invitation->kind) {
                'family_adult' => $this->joinFamily($invitee, $invitation),
                default => throw new NotFoundHttpException,
            };

            return $invitation->refresh();
        }, 2);
    }

    private function joinFamily(User $invitee, AccountInvitation $invitation): void
    {
        $groupId = (string) $invitation->family_group_id;
        $this->families->lock($groupId);
        $person = $this->families->ownPerson($invitee);
        $inviter = User::query()->findOrFail($invitation->invited_by);
        $live = FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at')->whereIn('member_role', ['holder', 'adult']);
        // An inviter who left the family meanwhile (or a dissolved one) can no longer let anyone in.
        if ((clone $live)->whereIn('person_id', Person::query()->select('id')->where('user_id', $inviter->id))->doesntExist()) {
            throw new AccountsProblem('invitation_ended', 409);
        }
        if ($live->where('person_id', $person->id)->exists()) {
            throw new AccountsProblem('already_member', 409);
        }
        $this->take($invitee, $invitation);

        $now = $this->clock->now();
        $member = $this->families->mapped(fn (): FamilyMember => FamilyMember::query()->create([
            'family_group_id' => $groupId, 'person_id' => $person->id, 'member_role' => 'adult', 'relationship' => $invitation->relationship,
            'can_manage_dependants' => true, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]));
        $this->audit->audit('family_member.added', $member, after: ['member_role' => 'adult', 'relationship' => $invitation->relationship]);
        $this->consent->write($invitee, $person->id, $this->consent->current(self::MEMBERSHIP)->firstOrFail(), 'given', 'family');
        AccountNotices::sendAfterCommit($inviter, 'accounts.invitation_accepted', ['name' => $person->display_name], personId: $person->id);
        $this->families->syncRoles($groupId);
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
        if ($invitation->status !== 'pending' || $invitation->expires_at->lessThanOrEqualTo($this->clock->now())) {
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
