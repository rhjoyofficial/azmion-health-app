<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * plan-WP-08 decision 4 (review R6, R21): FAD is held while the person is an active holder or adult of a group with at
 * least one other active member; CG while the person is the caregiver of an active link whose valid_until is NULL or
 * in the future. SyncPatientSideRoles is the only code that grants or revokes them; the hourly jobs run its repair.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function prsPatient(): array
{
    $user = FactorsFixtures::user(['PAT']);
    $person = Person::factory()->create(['user_id' => $user->id, 'created_by' => $user->id]);

    return [$user, $person];
}

function prsGroup(Person $holder): FamilyGroup
{
    $group = FamilyGroup::factory()->create(['max_members_snapshot' => 8]);
    FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);

    return $group->refresh();
}

function prsChild(FamilyGroup $group, User $by): Person
{
    $child = Person::factory()->dependant()->create(['created_by' => $by->id]);
    FamilyMember::factory()->create([
        'family_group_id' => $group->id, 'person_id' => $child->id, 'member_role' => 'dependant', 'relationship' => 'daughter',
        'can_manage_dependants' => false,
    ]);

    return $child;
}

/** @return list<string> the active role codes of $user, sorted */
function prsRoles(User $user): array
{
    /** @var list<string> */
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
        ->where('user_roles.user_id', $user->id)->whereNull('user_roles.revoked_at')
        ->orderBy('roles.code')->pluck('roles.code')->all();
}

function prsSync(User ...$users): void
{
    foreach ($users as $user) {
        app(SyncPatientSideRoles::class)->handle($user->refresh());
    }
}

it('gives FAD to a holder with one child, and not to a holder alone (decision 4, R6)', function (): void {
    [$parent, $parentP] = prsPatient();
    [$alone, $aloneP] = prsPatient();
    prsChild(prsGroup($parentP), $parent);
    prsGroup($aloneP);

    prsSync($parent, $alone);

    expect(prsRoles($parent))->toBe(['FAD', 'PAT'])
        ->and(prsRoles($alone))->toBe(['PAT']);
});

it('does not count a pending invitation as a member: a holder with only an invitation has no FAD', function (): void {
    [$holder, $holderP] = prsPatient();
    $group = prsGroup($holderP);
    DB::insert(
        "INSERT INTO account_invitations (kind, phone_hash, phone_last3, family_group_id, invite_code_hash, invited_by, status, expires_at)
         VALUES ('family_adult', decode(?, 'hex'), '123', ?, decode(?, 'hex'), ?, 'pending', ?)",
        [bin2hex(random_bytes(32)), $group->id, bin2hex(random_bytes(32)), $holder->id, CarbonImmutable::now()->addDays(7)],
    );

    prsSync($holder);

    expect(prsRoles($holder))->toBe(['PAT']);
});

it('gives FAD to every active adult of a group with another member and takes it from one who left', function (): void {
    [$holder, $holderP] = prsPatient();
    [$adult, $adultP] = prsPatient();
    $group = prsGroup($holderP);
    $row = FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $adultP->id]);

    prsSync($holder, $adult);
    expect(prsRoles($holder))->toBe(['FAD', 'PAT'])->and(prsRoles($adult))->toBe(['FAD', 'PAT']);

    DB::table('family_members')->where('id', $row->id)->update(['left_at' => CarbonImmutable::now()]);
    prsSync($holder, $adult);

    expect(prsRoles($adult))->toBe(['PAT'])
        ->and(prsRoles($holder))->toBe(['PAT']);
});

it('takes FAD away with the last other member, and gives it back once', function (): void {
    [$parent, $parentP] = prsPatient();
    $group = prsGroup($parentP);
    $child = prsChild($group, $parent);
    prsSync($parent);

    DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => CarbonImmutable::now()]);
    prsSync($parent);
    expect(prsRoles($parent))->toBe(['PAT']);

    prsChild($group, $parent);
    prsSync($parent);
    prsSync($parent);

    expect(prsRoles($parent))->toBe(['FAD', 'PAT'])
        ->and(UserRole::query()->where('user_id', $parent->id)->whereNull('revoked_at')->count())->toBe(2);
});

it('gives CG to the caregiver of an active link and takes it when the link ends or passes its valid_until', function (string $end): void {
    [, $patient] = prsPatient();
    [$caregiver] = prsPatient();
    $link = CaregiverLink::factory()->active()->create([
        'person_id' => $patient->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $patient->user_id,
        'accepted_at' => CarbonImmutable::now()->subDay(), 'valid_until' => CarbonImmutable::now()->addDay(),
    ]);
    prsSync($caregiver);
    expect(prsRoles($caregiver))->toBe(['CG', 'PAT']);

    if ($end === 'revoked') {
        DB::table('caregiver_links')->where('id', $link->id)->update(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now()]);
    } else {
        $this->clock->set(CarbonImmutable::now()->addDays(2));
    }
    prsSync($caregiver);

    expect(prsRoles($caregiver))->toBe(['PAT']);
})->with(['revoked', 'expired by valid_until']);

it('keeps CG while another active link remains, and never gives CG for an invited link', function (): void {
    [, $first] = prsPatient();
    [, $second] = prsPatient();
    [$caregiver] = prsPatient();
    [$invited] = prsPatient();
    $a = CaregiverLink::factory()->active()->create(['person_id' => $first->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $first->user_id]);
    CaregiverLink::factory()->active()->create(['person_id' => $second->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $second->user_id]);
    CaregiverLink::factory()->create(['person_id' => $first->id, 'caregiver_user_id' => $invited->id, 'invited_by' => $first->user_id]);

    DB::table('caregiver_links')->where('id', $a->id)->update(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now()]);
    prsSync($caregiver, $invited);

    expect(prsRoles($caregiver))->toBe(['CG', 'PAT'])
        ->and(prsRoles($invited))->toBe(['PAT']);
});

it('writes the grant and the revoke through GrantRole and RevokeRole, with their audit rows', function (): void {
    [$parent, $parentP] = prsPatient();
    $child = prsChild(prsGroup($parentP), $parent);
    prsSync($parent);
    DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => CarbonImmutable::now()]);
    prsSync($parent);

    expect(DB::table('audit_logs')->where('action', 'user_role.granted')->where('after->user_id', $parent->id)->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'user_role.revoked')->count())->toBe(1);
});

it('never touches PAT, nor a user who is not a patient', function (): void {
    [$holder, $holderP] = prsPatient();
    prsGroup($holderP);
    $staff = FactorsFixtures::user(['OPS'], kind: 'staff');

    prsSync($holder, $staff);

    expect(prsRoles($holder))->toBe(['PAT'])
        ->and(prsRoles($staff))->toBe(['OPS']);
});

it('finds every patient-kind user whose FAD or CG disagrees with the counts, and the repair fixes each (hourly jobs, decision 15)', function (): void {
    [$planted] = prsPatient();
    UserRole::factory()->code('FAD')->create(['user_id' => $planted->id]);
    [$parent, $parentP] = prsPatient();
    prsChild(prsGroup($parentP), $parent);
    [$fine] = prsPatient();
    $sync = app(SyncPatientSideRoles::class);

    expect($sync->mismatchedUserIds())->toEqualCanonicalizing([$planted->id, $parent->id]);

    expect($sync->repair())->toBe(2)
        ->and(prsRoles($planted))->toBe(['PAT'])
        ->and(prsRoles($parent))->toBe(['FAD', 'PAT'])
        ->and(prsRoles($fine))->toBe(['PAT'])
        ->and($sync->mismatchedUserIds())->toBe([])
        ->and($sync->repair())->toBe(0);
});
