<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Actions\Invitations\CreateInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FamilySight;
use App\Modules\Accounts\Support\InviteLimit;
use App\Modules\Accounts\Support\IssuedInvitation;
use App\Modules\Accounts\Support\Relationship;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The holder invites an adult by phone number (plan-WP-08 decision 14, FR-ACC-03). Needs a step-up and no cool-off, for the
 * accepted adult manages every dependant: so the holder reads the names of the grown-up ones first and says that they agreed. What it refuses the holder can already see: the own number, a member's number,
 * a number already waiting, a full group. Whether the number has an account is never told. With no group named the first
 * one is made in the same transaction (decision 11).
 */
final class InviteFamilyAdult
{
    public function __construct(
        private readonly Families $families,
        private readonly CreateFamilyGroup $createGroup,
        private readonly CreateInvitation $invitations,
        private readonly SensitiveAction $sensitive,
        private readonly InviteLimit $limit,
        private readonly FamilySight $sight,
    ) {}

    /**
     * @param  string|null  $groupId  null: the actor holds no group yet
     * @param  string  $phone  E.164
     * @param  bool  $agreed  the grown-up dependants agreed to the new adult
     * @param  list<string>  $dependants  the rows of those whose names the form showed
     */
    public function handle(User $actor, ?string $groupId, string $phone, Relationship $relationship, bool $agreed = false, array $dependants = []): IssuedInvitation
    {
        if ($groupId !== null) {
            $this->families->holder($actor, $groupId);
        }
        $this->sensitive->check($actor);
        $this->limit->count($actor);
        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $phone);
        if ($actor->phone_hash === $phoneHash) {
            throw new AccountsProblem('invite_self', 422, 'phone');
        }

        return DB::transaction(function () use ($actor, $groupId, $phone, $phoneHash, $relationship, $agreed, $dependants): IssuedInvitation {
            $groupId ??= $this->createGroup->handle($actor)->id;
            $this->families->lock($groupId);
            $this->families->holder($actor, $groupId);
            if (! $this->families->mayInviteAdults($actor, $groupId)) {
                throw new NotFoundHttpException;
            }
            $isMember = FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at')->whereIn('member_role', ['holder', 'adult'])
                ->whereIn('person_id', Person::query()->select('id')->whereIn('user_id', User::query()->select('id')->where('phone_hash', Bytea::literal($phoneHash))))->exists();
            if ($isMember) {
                throw new AccountsProblem('already_member', 409, 'phone');
            }

            $grown = $this->sight->grownDependants($groupId);
            if ($grown !== [] && ! $agreed) {
                throw new AccountsProblem('dependants_agreed_required', 422, 'agreed');
            }
            $named = FamilySight::assertShown($grown, $dependants, 'agreed');

            return $this->invitations->handle($actor, 'family_adult', $phone, groupId: $groupId, relationship: $relationship->value, agreedFor: $named);
        }, 2);
    }
}
