<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Accounts\Actions\Family\InviteFamilyAdult;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Relationship;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Only the holder lets an adult into a family, and that adult then manages every dependant (plan-WP-08 decisions 14 and 16).
 * So an invitation of a holder is over once the family is handed to someone else, and the accept asks for the holder, with
 * the permission of the send, whatever the invitation says.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A family of Karim (holder), Salma (adult) and a child, and Nasrin outside it. @return array{0: FamilyGroup, 1: User, 2: User, 3: FamilyMember, 4: Person, 5: User, 6: Person} */
function hoiFamily(): array
{
    [$old, $karim] = PeopleFixtures::patient('Karim Ali');
    [$new, $salma] = PeopleFixtures::patient('Salma');
    $group = PeopleFixtures::group($karim);
    $member = PeopleFixtures::adult($group, $salma);
    [$invitee, $invited] = PeopleFixtures::patient('Nasrin');

    return [$group, $old, $new, $member, PeopleFixtures::dependant($group), $invitee, $invited];
}

/** @return array{0: AccountInvitation, 1: string} */
function hoiInvite(User $by, string $url, User $to, array $form): array
{
    $sent = PeopleFixtures::api('POST', $url, ['phone' => $to->phone_enc, 'confirmed' => true, ...$form], PeopleFixtures::app($by, stepUp: true))->assertCreated()->json();

    return [AccountInvitation::query()->findOrFail($sent['id']), $sent['code']];
}

function hoiInviteAdult(User $by, FamilyGroup $group, User $to): array
{
    return hoiInvite($by, "/api/v1/families/{$group->id}/invitations", $to, ['relationship' => 'spouse']);
}

function hoiHandOver(User $by, FamilyGroup $group, FamilyMember $to, string $side): void
{
    if ($side === 'web') {
        PeopleFixtures::web($by, stepUp: true);
        PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $to->id], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();
    } else {
        PeopleFixtures::api('POST', "/api/v1/families/{$group->id}/holder", ['member_id' => $to->id], PeopleFixtures::app($by, stepUp: true))->assertSuccessful();
    }
    expect($to->refresh()->member_role)->toBe('holder');
}

function hoiAccept(User $invitee, AccountInvitation $row, string $code, string $side): TestResponse
{
    $form = ['code' => $code] + ($row->kind === 'caregiver' ? [] : ['ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]]);
    if ($side === 'web') {
        PeopleFixtures::web($invitee);

        return PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", $form);
    }

    return PeopleFixtures::api('POST', ($row->kind === 'caregiver' ? '/api/v1/caregiver-links/' : '/api/v1/family-invitations/').$row->id.'/accept', $form, PeopleFixtures::app($invitee));
}

function hoiExpectEnded(TestResponse $answer, string $side): void
{
    $side === 'web'
        ? expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.invitation_ended')])
        : $answer->assertConflict()->assertJsonPath('code', 'invitation_ended');
}

function hoiIsMember(FamilyGroup $group, Person $person): bool
{
    return FamilyMember::query()->where('family_group_id', $group->id)->where('person_id', $person->id)->exists();
}

it('a hand-over ends what the old holder sent, and the new holder invites the same number again', function (string $side): void {
    [$group, $old, $new, $member, $child, $invitee, $invited] = hoiFamily();
    [$row, $code] = hoiInviteAdult($old, $group, $invitee);
    // A dependant's move to their own login is about the dependant: the old holder still manages them.
    $move = AccountInvitation::factory()->create(['kind' => 'own_account', 'family_group_id' => $group->id, 'person_id' => $child->id, 'invite_code_hash' => null, 'invited_by' => $old->id]);

    hoiHandOver($old, $group, $member, $side);

    expect($row->refresh()->status)->toBe('cancelled')->and($move->refresh()->status)->toBe('pending')
        ->and(array_column(AccessFixtures::audits('invitation.cancelled'), 'subject_id'))->toBe([$row->id])
        ->and(AccessFixtures::audits('invitation.cancelled')[0]->reason)->toBe('holder_transferred');
    PeopleFixtures::web($invitee);
    expect(PeopleFixtures::page('/app/invitations')[1]['invitations'])->toBe([]);
    hoiExpectEnded(hoiAccept($invitee, $row, $code, $side), $side);
    expect(hoiIsMember($group, $invited))->toBeFalse();

    [$again, $newCode] = hoiInviteAdult($new, $group, $invitee);
    hoiAccept($invitee, $again, $newCode, $side);
    expect(hoiIsMember($group, $invited))->toBeTrue()->and($again->refresh()->status)->toBe('accepted');
})->with(['web', 'app']);

it('refuses at the accept an invitation whose sender is an adult of the family but not its holder', function (string $side): void {
    [$group, $old, , $member, , $invitee, $invited] = hoiFamily();
    [$row, $code] = hoiInviteAdult($old, $group, $invitee);
    hoiHandOver($old, $group, $member, 'app');
    // One that is still open, whatever left it so: the accept asks for itself.
    DB::table('account_invitations')->where('id', $row->id)->update(['status' => 'pending']);

    hoiExpectEnded(hoiAccept($invitee, $row, $code, $side), $side);

    expect(hoiIsMember($group, $invited))->toBeFalse()->and($row->refresh()->accepted_user_id)->toBeNull();
})->with(['web', 'app']);

it('refuses at the accept an invitation of a holder who lost the permission to invite', function (string $side): void {
    [$group, $old, , , , $invitee, $invited] = hoiFamily();
    [$row, $code] = hoiInviteAdult($old, $group, $invitee);
    $roles = DB::table('user_roles')->where('user_id', $old->id)->whereNull('revoked_at')->pluck('id');
    DB::table('user_roles')->whereIn('id', $roles)->update(['revoked_at' => now()]);
    app(PermissionSet::class)->flush();

    hoiExpectEnded(hoiAccept($invitee, $row, $code, $side), $side);
    expect(hoiIsMember($group, $invited))->toBeFalse();

    // The permission is the only thing that was missing.
    DB::table('user_roles')->whereIn('id', $roles)->update(['revoked_at' => null]);
    app(PermissionSet::class)->flush();
    hoiAccept($invitee, $row, $code, $side);
    expect(hoiIsMember($group, $invited))->toBeTrue();
})->with(['web', 'app']);

it('keeps the caregiver invitation of an old holder who still manages the dependant, and ends with the managing', function (string $side): void {
    [$group, $old, , $member, $child, $invitee] = hoiFamily();
    [$other] = PeopleFixtures::patient('Rafiq');
    $send = fn (User $to): array => hoiInvite($old, "/api/v1/profiles/{$child->id}/caregiver-links", $to, ['scopes' => ['bookings'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 2]]);
    [[$first, $firstCode], [$second, $secondCode]] = [$send($invitee), $send($other)];

    hoiHandOver($old, $group, $member, $side);
    expect([$first->refresh()->status, $second->refresh()->status])->toBe(['pending', 'pending']);
    hoiAccept($invitee, $first, $firstCode, $side);
    expect(CaregiverLink::query()->where('person_id', $child->id)->where('status', 'active')->pluck('caregiver_user_id')->all())->toBe([$invitee->id]);

    // The new holder takes the dependants away from the old one: nobody comes in on that word any more.
    DB::table('family_members')->where('family_group_id', $group->id)->where('member_role', 'adult')->update(['can_manage_dependants' => false]);
    hoiExpectEnded(hoiAccept($other, $second, $secondCode, $side), $side);
    expect(CaregiverLink::query()->where('person_id', $child->id)->count())->toBe(1);
})->with(['web', 'app']);

it('the send asks the permission again under the lock', function (): void {
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim);
    app()->instance(StepUpGate::class, new class implements StepUpGate
    {
        public function isFresh(): bool
        {
            return true;
        }
    });
    DB::table('user_roles')->where('user_id', $holder->id)->update(['revoked_at' => now()]);
    app(PermissionSet::class)->flush();

    expect(fn () => app(InviteFamilyAdult::class)->handle($holder, $group->id, '+8801711000321', Relationship::Spouse))->toThrow(NotFoundHttpException::class)
        ->and(AccountInvitation::query()->count())->toBe(0);
});
