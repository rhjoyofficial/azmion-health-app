<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Crypto\BlindIndex;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\InvitationTexts;
use App\Modules\Accounts\Support\InviteLimit;
use App\Modules\Accounts\Support\Moves\OwnAccountRefusals;
use App\Modules\Accounts\Support\Moves\OwnAccountWait;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A family manager starts the move of a dependant at the age to their own login (plan-WP-08 decision 38): an invitation
 * to the number they typed, without a code, for the young person proves the number by signing in. One waits for a child at a
 * time, whoever starts it and whatever the number. It writes the row itself and not through CreateInvitation, which is the
 * writer of the rows with a code. The other managers hear it at once and can cancel it before it can be accepted.
 */
final class StartOwnAccountMove
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly Families $families,
        private readonly SensitiveAction $sensitive,
        private readonly InviteLimit $limit,
        private readonly OwnAccountRefusals $refusals,
        private readonly OwnAccountWait $wait,
        private readonly InvitationTexts $texts,
        private readonly StillSignedIn $signedIn,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  string  $phone  E.164 */
    public function handle(User $actor, string $personId, string $phone): AccountInvitation
    {
        $this->authorize($actor, $personId);
        $this->sensitive->check($actor);
        $this->limit->count($actor);
        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $phone);
        if ($actor->phone_hash === $phoneHash) {
            throw new AccountsProblem('invite_self', 422, 'phone');
        }

        return DB::transaction(function () use ($actor, $personId, $phone, $phoneHash): AccountInvitation {
            $child = $this->guard->lock($personId);
            // Asked again under the locks, as InviteCaregiver does; and a start that waited comes from a session that is not over.
            $this->authorize($actor, $personId);
            $this->signedIn->assert($actor->id);
            if ($this->refusals->ofStart($child, $this->families->ownPerson($actor)) !== null) {
                throw new AccountsProblem('own_account_move_refused', 409);
            }
            $groupId = FamilyMember::query()->where('person_id', $child->id)->where('member_role', 'dependant')->whereNull('left_at')->value('family_group_id')
                ?? throw new NotFoundHttpException;
            $move = $this->write($actor, $child, (string) $groupId, $phone, $phoneHash);
            $this->wait->settle($move);
            $this->texts->sendAfterCommit($move->id, $phone, $phoneHash);

            return $move;
        }, 2);
    }

    /** The managers of a dependant and nobody else: not the own person, and an id tells nothing. */
    private function authorize(User $actor, string $personId): void
    {
        if ($this->guard->authorize($actor, $personId, Scope::Manage) !== PersonBasis::FamilyManager) {
            throw new NotFoundHttpException;
        }
    }

    private function write(User $actor, Person $child, string $groupId, string $phone, string $phoneHash): AccountInvitation
    {
        $now = $this->clock->now();
        $waiting = AccountInvitation::query()->where('kind', 'own_account')->where('person_id', $child->id)->where('status', 'pending');
        foreach ($waiting->where('expires_at', '<=', $now)->get() as $old) {
            $old->forceFill(['status' => 'expired', 'updated_at' => $now])->save();
            $this->audit->audit('invitation.expired', $old, before: ['status' => 'pending'], after: ['status' => 'expired']);
        }
        $move = (new AccountInvitation)->forceFill([
            'id' => (string) Str::uuid7(), 'kind' => 'own_account', 'phone_hash' => $phoneHash, 'phone_last3' => substr($phone, -3),
            'family_group_id' => $groupId, 'person_id' => $child->id, 'invite_code_hash' => null, 'invited_by' => $actor->id,
            'status' => 'pending', 'code_attempts' => 0, 'expires_at' => $now->addDays($this->settings->int('accounts.invite_valid_days')),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        try {
            DB::transaction(fn (): bool => $move->save());
        } catch (UniqueConstraintViolationException) {
            throw new AccountsProblem('already_invited', 409, 'phone');
        }
        $this->audit->audit('invitation.created', $move, after: ['kind' => 'own_account', 'family_group_id' => $groupId, 'person_id' => $child->id]);

        return $move;
    }
}
