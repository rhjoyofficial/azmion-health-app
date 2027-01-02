<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Invitations;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\InvitationTexts;
use App\Modules\Accounts\Support\IssuedInvitation;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * The one writer of an `account_invitations` row with a code (plan-WP-08 decision 14), inside the transaction of the
 * Action that decided the actor may invite (InviteFamilyAdult, InviteCaregiver). An open invitation of the same target
 * whose time has passed becomes `expired` first; a live one answers 409 `already_invited`. The SMS goes after the commit
 * and says nothing about who or why.
 */
final class CreateInvitation
{
    public function __construct(
        private readonly Families $families,
        private readonly InvitationTexts $texts,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly StillSignedIn $signedIn,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'family_adult'|'caregiver'  $kind
     * @param  string  $phone  E.164
     * @param  list<string>|null  $scopes  caregiver only
     * @param  list<string>  $agreedFor  family adult only: the grown-up dependants who agreed to the new adult, for the audit line
     */
    public function handle(
        User $actor,
        string $kind,
        string $phone,
        ?string $groupId = null,
        ?string $personId = null,
        ?string $relationship = null,
        ?array $scopes = null,
        ?CarbonImmutable $linkValidUntil = null,
        array $agreedFor = [],
    ): IssuedInvitation {
        // A send that waited for a lock, a new PIN or a sign-out of this account comes from a session that is over.
        $this->signedIn->assert($actor->id);
        $now = $this->clock->now();
        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $phone);
        $target = $groupId ?? $personId ?? throw new LogicException('an invitation has a target');
        $this->expirePassed($kind, $phoneHash, $groupId === null ? 'person_id' : 'family_group_id', $target, $now);

        $id = (string) Str::uuid7();
        $code = InviteCodeMac::newCode();
        $row = (new AccountInvitation)->forceFill([
            'id' => $id,
            'kind' => $kind,
            'phone_hash' => $phoneHash,
            'phone_last3' => substr($phone, -3),
            'family_group_id' => $groupId,
            'person_id' => $personId,
            'relationship' => $relationship,
            'scopes' => $scopes,
            'link_valid_until' => $linkValidUntil,
            'invite_code_hash' => InviteCodeMac::of($id, $code),
            'invited_by' => $actor->id,
            'status' => 'pending',
            'code_attempts' => 0,
            'expires_at' => $now->addDays($this->settings->int('accounts.invite_valid_days')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        try {
            $this->families->mapped(fn (): bool => $row->save());
        } catch (UniqueConstraintViolationException) {
            throw new AccountsProblem('already_invited', 409, 'phone');
        }
        $this->audit->audit('invitation.created', $row, after: [
            'kind' => $kind, 'family_group_id' => $groupId, 'person_id' => $personId, 'relationship' => $relationship, 'scopes' => $scopes,
            'link_valid_until' => $linkValidUntil?->toIso8601ZuluString(), ...($agreedFor === [] ? [] : ['agreed_for' => $agreedFor]),
        ]);
        $this->texts->sendAfterCommit($id, $phone, $phoneHash);

        return new IssuedInvitation($row, $code);
    }

    private function expirePassed(string $kind, string $phoneHash, string $column, string $target, CarbonImmutable $now): void
    {
        AccountInvitation::query()->where('kind', $kind)->where('phone_hash', Bytea::literal($phoneHash))->where($column, $target)
            ->where('status', 'pending')->where('expires_at', '<=', $now)->get()->each(function (AccountInvitation $old) use ($now): void {
                $old->forceFill(['status' => 'expired', 'updated_at' => $now])->save();
                $this->audit->audit('invitation.expired', $old, before: ['status' => 'pending'], after: ['status' => 'expired']);
            });
    }
}
