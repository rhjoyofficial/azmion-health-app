<?php

declare(strict_types=1);

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditContext;
use App\Core\Auth\BasePolicy;
use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\ShareResolver;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\HelperFixtures;

/*
 * plan-WP-08 decision 3, 19, 48 and 49, Risks 1: who may touch whose data. One class decides (PersonAccess); the two
 * Core resolvers are bound to it. The matrix: viewer relation x person state x scope (all 13) x grant state x grant
 * source; a basis exists only in the cells decision 3 names. A second pass covers the field groups of decision 48, a
 * time-travel pass crosses each valid_until and the end of the restore window.
 */

const PAM_SCOPES = [
    'profile', 'bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'vault_all', 'vault_item', 'payments',
    'recordings', 'act_for', 'manage', 'removed_record', 'switched_off_record',
];

/** The scopes a grant row may hold (access_grants.scope after migration 003030). */
const PAM_GRANT_SCOPES = [
    'profile', 'bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'vault_all', 'payments', 'recordings', 'act_for',
];

const PAM_ALL_FIELDS = [
    'display_name', 'age', 'sex', 'birth_date', 'preferred_language', 'upazila_id', 'blood_group', 'allergies',
    'conditions', 'nid', 'address', 'completeness_pct', 'missing_fields',
];

const PAM_EDIT_FIELDS = [
    'display_name', 'birth_date', 'sex', 'preferred_language', 'upazila_id', 'blood_group', 'allergies', 'conditions',
    'nid', 'address',
];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A patient login with its own person row. */
function pamPatient(?string $name = null): array
{
    $user = FactorsFixtures::user(['PAT']);
    $person = Person::factory()->create(['user_id' => $user->id, 'created_by' => $user->id, 'display_name' => $name ?? 'Adult']);

    return [$user, $person];
}

/** A family group with $holder as its live holder row. */
function pamGroup(Person $holder, int $max = 12): FamilyGroup
{
    $group = FamilyGroup::factory()->create(['max_members_snapshot' => $max]);
    FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);

    return $group->refresh();
}

function pamAdult(FamilyGroup $group, Person $person, bool $manages = true): FamilyMember
{
    return FamilyMember::factory()->adult()->create([
        'family_group_id' => $group->id, 'person_id' => $person->id, 'can_manage_dependants' => $manages,
    ]);
}

function pamDependant(FamilyGroup $group, User $createdBy): Person
{
    $person = Person::factory()->dependant()->create(['created_by' => $createdBy->id, 'display_name' => 'Child']);
    FamilyMember::factory()->create([
        'family_group_id' => $group->id, 'person_id' => $person->id, 'member_role' => 'dependant',
        'relationship' => 'son', 'can_manage_dependants' => false,
    ]);

    return $person;
}

/** Removes a dependant (RemoveDependant's two writes) $daysAgo days before now. */
function pamRemove(Person $dependant, int $daysAgo): void
{
    $at = CarbonImmutable::now()->subDays($daysAgo);
    DB::table('family_members')->where('person_id', $dependant->id)->whereNull('left_at')->update(['left_at' => $at]);
    DB::table('persons')->where('id', $dependant->id)->update(['deleted_at' => $at]);
    // Nobody can be removed from a family before it stood: its members were in it by then.
    DB::table('family_members')->whereIn('family_group_id', DB::table('family_members')->where('person_id', $dependant->id)->select('family_group_id'))
        ->where('joined_at', '>', $at->subDay())->update(['joined_at' => $at->subDay()]);
}

/** A live grant row; $source family_share by default. */
function pamGrant(Person $person, User $grantee, string $scope, array $extra = []): AccessGrant
{
    return AccessGrant::factory()->create([
        'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $grantee->id, 'scope' => $scope,
        'valid_from' => CarbonImmutable::now()->subHour(), 'granted_by' => $person->user_id ?? $grantee->id, ...$extra,
    ]);
}

/** An active caregiver link of $caregiver on $person with a live grant per scope (profile comes with every link). */
function pamCaregiver(Person $person, User $caregiver, array $scopes, array $link = []): CaregiverLink
{
    $row = CaregiverLink::factory()->active()->create([
        'person_id' => $person->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $person->user_id ?? $caregiver->id,
        'accepted_at' => CarbonImmutable::now()->subDay(), ...$link,
    ]);
    foreach (array_unique(['profile', ...$scopes]) as $scope) {
        pamGrant($person, $caregiver, $scope, ['source' => 'caregiver_link', 'caregiver_link_id' => $row->id]);
    }

    return $row;
}

/**
 * The answers for every scope, as [scope => basis value or null], asked fresh (a new request each time).
 *
 * @return array<string, string|null>
 */
function pamAnswers(User $viewer, Person|string $person): array
{
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);
    $id = $person instanceof Person ? $person->id : $person;
    $out = [];
    foreach (PAM_SCOPES as $scope) {
        $out[$scope] = $access->basis($viewer, $id, Scope::from($scope))?->value;
    }

    return $out;
}

/** @param list<string> $scopes @return array<string, string|null> */
function pamExpect(?string $basis, array $scopes): array
{
    $out = [];
    foreach (PAM_SCOPES as $scope) {
        $out[$scope] = in_array($scope, $scopes, true) ? $basis : null;
    }

    return $out;
}

function pamAllBut(string ...$except): array
{
    return array_values(array_diff(PAM_SCOPES, $except));
}

/**
 * The family of the matrix: group G with a holder, an adult who manages, an adult who does not, an adult who left, an
 * active dependant, a dependant removed inside the restore window, one removed after it, one moved to an own account
 * and one erased; group G2 with its own holder; a stranger, a doctor and a staff user.
 *
 * @return array<string, mixed>
 */
function pamWorld(): array
{
    [$holder, $holderP] = pamPatient('Holder');
    $g = pamGroup($holderP);
    [$manager, $managerP] = pamPatient('Manager');
    pamAdult($g, $managerP);
    [$plain, $plainP] = pamPatient('Plain');
    pamAdult($g, $plainP, manages: false);
    [$left, $leftP] = pamPatient('Left');
    pamAdult($g, $leftP);
    $dep = pamDependant($g, $holder);
    $removed = pamDependant($g, $holder);
    $removedOld = pamDependant($g, $holder);
    $moved = pamDependant($g, $holder);
    $erasedDep = pamDependant($g, $holder);
    DB::table('family_members')->where('person_id', $leftP->id)->update(['left_at' => CarbonImmutable::now()->subDay()]);
    pamRemove($removed, 5);
    pamRemove($removedOld, 40);
    // The own-account move: the member row ends, then the login is set (the deferred check of decision 12).
    $movedUser = FactorsFixtures::user(['PAT']);
    DB::table('family_members')->where('person_id', $moved->id)->update(['left_at' => CarbonImmutable::now()->subDay()]);
    DB::table('persons')->where('id', $moved->id)->update(['user_id' => $movedUser->id, 'own_account_moved_at' => CarbonImmutable::now()->subDay()]);
    DB::table('persons')->where('id', $erasedDep->id)->update(['erased_at' => CarbonImmutable::now()->subHour()]);

    [$other, $otherP] = pamPatient('Other');
    $g2 = pamGroup($otherP);
    pamDependant($g2, $other);

    [$stranger] = pamPatient('Stranger');
    [$erasedUser, $erasedP] = pamPatient('Erased');
    DB::table('persons')->where('id', $erasedP->id)->update(['erased_at' => CarbonImmutable::now()->subHour()]);
    $doctor = Doctor::factory()->create();
    $staff = FactorsFixtures::user(['ADM'], kind: 'staff');

    return compact('holder', 'holderP', 'g', 'manager', 'managerP', 'plain', 'plainP', 'left', 'leftP', 'dep',
        'removed', 'removedOld', 'moved', 'movedUser', 'erasedDep', 'other', 'otherP', 'g2', 'stranger', 'erasedUser',
        'erasedP', 'doctor', 'staff');
}

it('answers own for the own person in every scope but the two of a record out of use, and null once the person is erased', function (): void {
    $w = pamWorld();

    expect(pamAnswers($w['holder'], $w['holderP']))->toBe(pamExpect('own', pamAllBut('removed_record', 'switched_off_record')))
        ->and(pamAnswers($w['erasedUser'], $w['erasedP']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['movedUser'], $w['moved']))->toBe(pamExpect('own', pamAllBut('removed_record', 'switched_off_record')));
});

it('answers family_manager to the holder and a managing adult for an active dependant, in every scope but the two of a record out of use (RL-04)', function (string $viewer): void {
    $w = pamWorld();

    expect(pamAnswers($w[$viewer], $w['dep']))->toBe(pamExpect('family_manager', pamAllBut('removed_record', 'switched_off_record')));
})->with(['holder', 'manager']);

it('answers null for a dependant to an adult without manage, an adult who left, an adult of another group, a stranger, a doctor and staff', function (string $viewer): void {
    $w = pamWorld();
    $user = $viewer === 'doctor' ? $w['doctor']->user : $w[$viewer];

    expect(pamAnswers($user, $w['dep']))->toBe(pamExpect(null, []));
})->with(['plain', 'left', 'other', 'stranger', 'doctor', 'staff']);

it('never lets one adult read another adult without a share, holder included (RL-04)', function (): void {
    $w = pamWorld();

    expect(pamAnswers($w['holder'], $w['managerP']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['manager'], $w['holderP']))->toBe(pamExpect(null, []));
});

it('answers only removed_record to a manager inside the restore window, and null after it (decision 49)', function (): void {
    $w = pamWorld();

    expect(pamAnswers($w['holder'], $w['removed']))->toBe(pamExpect('family_manager', ['removed_record']))
        ->and(pamAnswers($w['manager'], $w['removed']))->toBe(pamExpect('family_manager', ['removed_record']))
        ->and(pamAnswers($w['holder'], $w['removedOld']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['left'], $w['removed']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['plain'], $w['removed']))->toBe(pamExpect(null, []));
});

it('answers null to the managers of a dependant who moved to an own account, and of an erased dependant', function (): void {
    $w = pamWorld();

    expect(pamAnswers($w['holder'], $w['moved']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['holder'], $w['erasedDep']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['manager'], $w['erasedDep']))->toBe(pamExpect(null, []));
});

it('answers null for every scope to everybody about a switched-off adult: self, a manager, a sharer and a caregiver (CR-28, decision 51)', function (): void {
    $w = pamWorld();
    [$caregiver] = pamPatient('Caregiver');
    pamCaregiver($w['managerP'], $caregiver, ['bookings', 'act_for', 'prescriptions']);
    pamGrant($w['managerP'], $w['plain'], 'consults');
    expect(pamAnswers($caregiver, $w['managerP'])['bookings'])->toBe('caregiver')
        ->and(pamAnswers($w['plain'], $w['managerP'])['consults'])->toBe('shared');

    DeletionFixtures::off($w['managerP']);

    foreach (['manager', 'holder', 'plain', 'stranger', 'staff'] as $viewer) {
        expect(pamAnswers(User::query()->findOrFail($w[$viewer]->id), $w['managerP']))->toBe(pamExpect(null, []), $viewer);
    }
    expect(pamAnswers($caregiver, $w['managerP']))->toBe(pamExpect(null, []))
        ->and(app(PersonAccess::class)->anyBasis($caregiver, $w['managerP']->id))->toBeNull()
        ->and(app(PersonAccess::class)->anyBasis($w['plain'], $w['managerP']->id))->toBeNull()
        ->and(app(PersonAccess::class)->readableFields($w['manager'], $w['managerP']->id))->toBe([])
        ->and(app(PersonAccess::class)->editableFields($w['manager'], $w['managerP']->id))->toBe([]);
});

it('answers only switched_off_record about a switched-off dependant, and only to a manager who is not off (CR-28, decision 51)', function (): void {
    $w = pamWorld();
    [$caregiver] = pamPatient('Caregiver');
    pamCaregiver($w['dep'], $caregiver, ['bookings', 'act_for']);
    pamGrant($w['dep'], $w['plain'], 'consults');
    DeletionFixtures::off($w['dep'], $w['holder']);

    expect(pamAnswers($w['holder'], $w['dep']))->toBe(pamExpect('family_manager', ['switched_off_record']))
        ->and(pamAnswers($w['manager'], $w['dep']))->toBe(pamExpect('family_manager', ['switched_off_record']))
        ->and(app(PersonAccess::class)->anyBasis($w['manager'], $w['dep']->id))->toBeNull();
    foreach (['plain', 'left', 'other', 'stranger', 'staff'] as $viewer) {
        expect(pamAnswers($w[$viewer], $w['dep']))->toBe(pamExpect(null, []), $viewer);
    }
    expect(pamAnswers($caregiver, $w['dep']))->toBe(pamExpect(null, []));

    DeletionFixtures::off($w['managerP']);
    expect(pamAnswers(User::query()->findOrFail($w['manager']->id), $w['dep']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['holder'], $w['dep']))->toBe(pamExpect('family_manager', ['switched_off_record']));
});

it('gives nothing about a removed dependant who is switched off, inside the restore window or after it (CR-28, decisions 49 and 51)', function (): void {
    $w = pamWorld();
    DeletionFixtures::off($w['removed'], $w['holder']);
    DeletionFixtures::off($w['removedOld'], $w['holder']);

    expect(pamAnswers($w['holder'], $w['removed']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['holder'], $w['removedOld']))->toBe(pamExpect(null, []));
});

it('gives everything back as it was when the request ends without an erasure, and asks no other request (CR-28)', function (): void {
    $w = pamWorld();
    $before = pamAnswers($w['holder'], $w['dep']);
    $request = DeletionFixtures::off($w['dep'], $w['holder']);

    DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'cancelled']);
    expect(pamAnswers($w['holder'], $w['dep']))->toBe($before);

    DeletionFixtures::asked($w['dep'], $w['holder'], ['status' => 'waiting_patient']);
    expect(pamAnswers($w['holder'], $w['dep']))->toBe($before);
});

it('answers caregiver for exactly the scopes of the live grants of an active link, no scope implying another (RL-05)', function (): void {
    [, $patient] = pamPatient('Cared for');
    [$caregiver] = pamPatient('Caregiver');
    pamCaregiver($patient, $caregiver, ['bookings', 'payments']);

    expect(pamAnswers($caregiver, $patient))->toBe(pamExpect('caregiver', ['profile', 'bookings', 'payments']));
});

it('answers null to a caregiver for a grant that is revoked, not yet valid, past its end, for another scope or another person', function (): void {
    [, $patient] = pamPatient('Cared for');
    [, $otherPerson] = pamPatient('Someone else');
    [$caregiver] = pamPatient('Caregiver');
    $link = pamCaregiver($patient, $caregiver, []);
    $now = CarbonImmutable::now();
    $linkRow = ['source' => 'caregiver_link', 'caregiver_link_id' => $link->id];
    pamGrant($patient, $caregiver, 'consults', [...$linkRow, 'revoked_at' => $now->subMinute()]);
    pamGrant($patient, $caregiver, 'prescriptions', [...$linkRow, 'valid_from' => $now->addHour()]);
    pamGrant($patient, $caregiver, 'payments', [...$linkRow, 'valid_from' => $now->subDays(3), 'valid_until' => $now->subMinute()]);
    $otherLink = pamCaregiver($otherPerson, $caregiver, ['vault_all']);

    expect(pamAnswers($caregiver, $patient))->toBe(pamExpect('caregiver', ['profile']))
        ->and(pamAnswers($caregiver, $otherPerson))->toBe(pamExpect('caregiver', ['profile', 'vault_all']))
        ->and($otherLink->person_id)->toBe($otherPerson->id);
});

it('answers null to a caregiver whose link is revoked, expired by valid_until before the job ran, or never accepted', function (string $state): void {
    [, $patient] = pamPatient('Cared for');
    [$caregiver] = pamPatient('Caregiver');
    $now = CarbonImmutable::now();
    $link = match ($state) {
        'revoked' => ['status' => 'revoked', 'revoked_at' => $now->subMinute()],
        'expired' => ['accepted_at' => $now->subDays(10), 'valid_until' => $now->subMinute()],
        'invited' => ['status' => 'invited', 'accepted_at' => null, 'invite_code_hash' => 'x'],
    };
    pamCaregiver($patient, $caregiver, ['bookings'], $link);

    expect(pamAnswers($caregiver, $patient))->toBe(pamExpect(null, []));
})->with(['revoked', 'expired', 'invited']);

it('answers null to a caregiver of an erased person, and never manage, removed_record or switched_off_record to a caregiver with every grant', function (): void {
    [, $patient] = pamPatient('Cared for');
    [$caregiver] = pamPatient('Caregiver');
    pamCaregiver($patient, $caregiver, PAM_GRANT_SCOPES);

    expect(pamAnswers($caregiver, $patient))->toBe(pamExpect('caregiver', PAM_GRANT_SCOPES));

    DB::table('persons')->where('id', $patient->id)->update(['erased_at' => CarbonImmutable::now()]);
    expect(pamAnswers($caregiver, $patient))->toBe(pamExpect(null, []));
});

it('answers shared for a live family share between two adults of a common group, for its own scopes only (decision 17)', function (): void {
    $w = pamWorld();
    pamGrant($w['holderP'], $w['plain'], 'profile');
    pamGrant($w['holderP'], $w['plain'], 'consults');
    $now = CarbonImmutable::now();
    pamGrant($w['holderP'], $w['plain'], 'payments', ['revoked_at' => $now->subMinute()]);
    pamGrant($w['holderP'], $w['plain'], 'bookings', ['valid_from' => $now->addHour()]);
    pamGrant($w['holderP'], $w['plain'], 'vault_all', ['valid_from' => $now->subDays(2), 'valid_until' => $now->subMinute()]);
    pamGrant($w['managerP'], $w['plain'], 'prescriptions');

    expect(pamAnswers($w['plain'], $w['holderP']))->toBe(pamExpect('shared', ['profile', 'consults']))
        ->and(pamAnswers($w['plain'], $w['managerP']))->toBe(pamExpect('shared', ['prescriptions']));
});

it('answers null to an adult who left for a live family share row: the common group is gone (named cell)', function (): void {
    $w = pamWorld();
    pamGrant($w['holderP'], $w['left'], 'profile');
    pamGrant($w['dep'], $w['left'], 'bookings');

    expect(pamAnswers($w['left'], $w['holderP']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['left'], $w['dep']))->toBe(pamExpect(null, []));
});

it('answers null for a family share to someone who shares no group, and for a share on a removed or erased dependant', function (): void {
    $w = pamWorld();
    pamGrant($w['holderP'], $w['other'], 'profile');
    pamGrant($w['removed'], $w['plain'], 'profile');
    pamGrant($w['erasedDep'], $w['plain'], 'profile');

    expect(pamAnswers($w['other'], $w['holderP']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['plain'], $w['removed']))->toBe(pamExpect(null, []))
        ->and(pamAnswers($w['plain'], $w['erasedDep']))->toBe(pamExpect(null, []));
});

it('keeps a family share when the caregiver link to the same user ended: shared for the share, null for the link (named cell)', function (): void {
    $w = pamWorld();
    pamCaregiver($w['holderP'], $w['plain'], ['bookings'], ['status' => 'revoked', 'revoked_at' => CarbonImmutable::now()->subMinute()]);
    pamGrant($w['holderP'], $w['plain'], 'consults');

    expect(pamAnswers($w['plain'], $w['holderP']))->toBe(pamExpect('shared', ['consults']));
});

it('answers shared to a doctor for a live doctor share of their own doctor row, and never for another doctor or a user grantee', function (): void {
    [$patientUser, $patient] = pamPatient('Patient');
    $doctor = Doctor::factory()->create();
    $otherDoctor = Doctor::factory()->create();
    AccessGrant::factory()->doctorShare()->create([
        'person_id' => $patient->id, 'grantee_id' => $doctor->id, 'granted_by' => $patientUser->id,
        'valid_from' => CarbonImmutable::now()->subHour(),
    ]);

    expect(pamAnswers($doctor->user, $patient))->toBe(pamExpect('shared', ['vault_all']))
        ->and(pamAnswers($otherDoctor->user, $patient))->toBe(pamExpect(null, []));
});

it('crosses each valid_until and the end of the restore window with the clock (time-travel pass)', function (): void {
    $w = pamWorld();
    $now = CarbonImmutable::now();
    [, $patient] = pamPatient('Cared for');
    [$caregiver] = pamPatient('Caregiver');
    pamCaregiver($patient, $caregiver, ['bookings'], ['valid_until' => $now->addDays(2)]);
    pamGrant($w['holderP'], $w['plain'], 'profile', ['valid_until' => $now->addDay()]);
    pamRemove($w['dep'], 29);

    expect(pamAnswers($caregiver, $patient)['bookings'])->toBe('caregiver')
        ->and(pamAnswers($w['plain'], $w['holderP'])['profile'])->toBe('shared')
        ->and(pamAnswers($w['holder'], $w['dep'])['removed_record'])->toBe('family_manager');

    $this->clock->set($now->addDays(1)->addMinute());
    expect(pamAnswers($w['plain'], $w['holderP'])['profile'])->toBeNull()
        ->and(pamAnswers($w['holder'], $w['dep'])['removed_record'])->toBeNull()
        ->and(pamAnswers($caregiver, $patient)['bookings'])->toBe('caregiver');

    $this->clock->set($now->addDays(2)->addMinute());
    expect(pamAnswers($caregiver, $patient))->toBe(pamExpect(null, []));
});

it('gives each reader the field groups of decision 48, for reading and for editing', function (): void {
    $w = pamWorld();
    $fields = function (User $viewer, Person $person): array {
        app()->forgetScopedInstances();
        $access = app(PersonAccess::class);

        return [$access->readableFields($viewer, $person->id), $access->editableFields($viewer, $person->id)];
    };
    $display = ['display_name', 'age', 'sex'];
    $health = ['blood_group', 'allergies', 'conditions'];
    $localeArea = ['preferred_language', 'upazila_id'];
    [, $patient] = pamPatient('Cared for');
    [$cgProfile] = pamPatient('A');
    [$cgActFor] = pamPatient('B');
    [$cgRx] = pamPatient('C');
    pamCaregiver($patient, $cgProfile, []);
    pamCaregiver($patient, $cgActFor, ['act_for']);
    pamCaregiver($patient, $cgRx, ['prescriptions']);
    pamGrant($w['holderP'], $w['plain'], 'profile');
    pamGrant($w['managerP'], $w['plain'], 'consults');

    expect($fields($w['holder'], $w['holderP']))->toBe([PAM_ALL_FIELDS, PAM_EDIT_FIELDS])
        ->and($fields($w['manager'], $w['dep']))->toBe([PAM_ALL_FIELDS, PAM_EDIT_FIELDS])
        ->and($fields($cgProfile, $patient))->toBe([$display, []])
        ->and($fields($cgActFor, $patient))->toBe([[...$display, ...$localeArea], $localeArea])
        ->and($fields($cgRx, $patient))->toBe([[...$display, ...$health], []])
        ->and($fields($w['plain'], $w['holderP']))->toBe([$display, []])
        ->and($fields($w['plain'], $w['managerP']))->toBe([$health, []])
        ->and($fields($w['stranger'], $w['holderP']))->toBe([[], []])
        ->and($fields($w['holder'], $w['removed']))->toBe([[], []]);
});

it('binds the two Core resolvers to PersonAccess: acting for is family_manager or caregiver, a share is shared or caregiver', function (): void {
    $w = pamWorld();
    [, $patient] = pamPatient('Cared for');
    [$caregiver] = pamPatient('Caregiver');
    pamCaregiver($patient, $caregiver, ['bookings']);
    pamGrant($w['holderP'], $w['plain'], 'profile');
    $ask = function (string $contract, User $user, Person $person, string $scope): bool {
        app()->forgetScopedInstances();
        $resolver = app($contract);

        return $contract === ActingForResolver::class
            ? $resolver->actsFor($user, $person->id, $scope)
            : $resolver->hasShare($user, $person->id, $scope);
    };

    expect($ask(ActingForResolver::class, $w['holder'], $w['dep'], 'bookings'))->toBeTrue()
        ->and($ask(ActingForResolver::class, $caregiver, $patient, 'bookings'))->toBeTrue()
        ->and($ask(ActingForResolver::class, $caregiver, $patient, 'prescriptions'))->toBeFalse()
        ->and($ask(ActingForResolver::class, $w['holder'], $w['holderP'], 'bookings'))->toBeFalse()
        ->and($ask(ActingForResolver::class, $w['plain'], $w['holderP'], 'profile'))->toBeFalse()
        ->and($ask(ActingForResolver::class, $w['holder'], $w['dep'], 'not_a_scope'))->toBeFalse()
        ->and($ask(ShareResolver::class, $w['plain'], $w['holderP'], 'profile'))->toBeTrue()
        ->and($ask(ShareResolver::class, $caregiver, $patient, 'bookings'))->toBeTrue()
        ->and($ask(ShareResolver::class, $caregiver, $patient, 'payments'))->toBeFalse()
        ->and($ask(ShareResolver::class, $w['holder'], $w['dep'], 'bookings'))->toBeFalse()
        ->and($ask(ShareResolver::class, $w['holder'], $w['holderP'], 'profile'))->toBeFalse();
});

it('refuses a wildcard and a scope built from parts in both resolvers, asked directly, for a viewer who holds every grant (finding D-1)', function (): void {
    [, $patient] = pamPatient('Cared for');
    [$caregiver] = pamPatient('Caregiver');
    pamCaregiver($patient, $caregiver, PAM_GRANT_SCOPES);
    $wild = '*';
    $built = 'vault_'.$wild;

    expect(app(ActingForResolver::class)->actsFor($caregiver, $patient->id, $wild))->toBeFalse()
        ->and(app(ActingForResolver::class)->actsFor($caregiver, $patient->id, $built))->toBeFalse()
        ->and(app(ShareResolver::class)->hasShare($caregiver, $patient->id, $wild))->toBeFalse()
        ->and(app(ShareResolver::class)->hasShare($caregiver, $patient->id, $built))->toBeFalse()
        ->and(app(ActingForResolver::class)->actsFor($caregiver, $patient->id, 'vault_all'))->toBeTrue();
});

it('answers a vault_item share only for the item it names', function (): void {
    [, $patient] = pamPatient('Patient');
    $w = pamWorld();
    pamAdult($w['g'], $patient, manages: false);
    $item = (string) Str::uuid7();
    pamGrant($patient, $w['plain'], 'vault_item', ['item_type' => 'vault_item', 'item_id' => $item]);

    expect(app(ShareResolver::class)->hasShare($w['plain'], $patient->id, 'vault_item', $item))->toBeTrue()
        ->and(app(ShareResolver::class)->hasShare($w['plain'], $patient->id, 'vault_item', (string) Str::uuid7()))->toBeFalse()
        ->and(app(ShareResolver::class)->hasShare($w['plain'], $patient->id, 'vault_item'))->toBeFalse();
});

it('writes acting for into the audit context on a yes as family_manager or caregiver, never for shared or a plain basis read (decision 19)', function (): void {
    $w = pamWorld();
    pamGrant($w['holderP'], $w['plain'], 'profile');
    $context = fn (): ?string => app(AuditContext::class)->actingForPersonId();

    app()->forgetScopedInstances();
    app(PersonAccess::class)->basis($w['holder'], $w['dep']->id, Scope::Bookings);
    expect($context())->toBeNull();

    app(PersonAccess::class)->allows($w['plain'], $w['holderP']->id, Scope::Profile);
    expect($context())->toBeNull();

    expect(app(PersonAccess::class)->allows($w['holder'], $w['dep']->id, Scope::Bookings))->toBe(PersonBasis::FamilyManager)
        ->and($context())->toBe($w['dep']->id);
});

it('marks acting for through BasePolicy::actingFor too, so a later module policy needs no call of its own (decision 19)', function (): void {
    $w = pamWorld();
    $policy = new class extends BasePolicy
    {
        public function ask(User $user, string $personId): bool
        {
            return $this->actingFor($user, $personId, Scope::Bookings->value);
        }
    };

    app()->forgetScopedInstances();
    expect($policy->ask($w['holder'], $w['dep']->id))->toBeTrue()
        ->and(app(AuditContext::class)->actingForPersonId())->toBe($w['dep']->id);
});

it('refuses a second, different person to act for in one request (a bug, caught here)', function (): void {
    $w = pamWorld();
    $second = pamDependant($w['g'], $w['holder']);

    app()->forgetScopedInstances();
    app(PersonAccess::class)->allows($w['holder'], $w['dep']->id, Scope::Bookings);
    app(PersonAccess::class)->allows($w['holder'], $w['dep']->id, Scope::Profile);

    expect(fn () => app(PersonAccess::class)->allows($w['holder'], $second->id, Scope::Bookings))->toThrow(LogicException::class);
});

it('answers authorize() with the basis, or a 404 (never a 403) when there is none', function (): void {
    $w = pamWorld();

    app()->forgetScopedInstances();
    expect(app(PersonAccess::class)->authorize($w['holder'], $w['dep']->id, Scope::Manage))->toBe(PersonBasis::FamilyManager)
        ->and(fn () => app(PersonAccess::class)->authorize($w['stranger'], $w['dep']->id, Scope::Profile))
        ->toThrow(NotFoundHttpException::class);
});

it('maps the Accounts basis to the Core access-log basis (decision 19)', function (): void {
    expect(PersonAccess::accessBasis(PersonBasis::Own))->toBe(AccessBasis::Own)
        ->and(PersonAccess::accessBasis(PersonBasis::FamilyManager))->toBe(AccessBasis::ActingFor)
        ->and(PersonAccess::accessBasis(PersonBasis::Caregiver))->toBe(AccessBasis::ActingFor)
        ->and(PersonAccess::accessBasis(PersonBasis::Shared))->toBe(AccessBasis::Share);
});

it('is bound scoped with no cache across requests: a revoke applies on the next request (decision 3)', function (): void {
    [, $patient] = pamPatient('Cared for');
    [$caregiver] = pamPatient('Caregiver');
    pamCaregiver($patient, $caregiver, ['bookings']);

    app()->forgetScopedInstances();
    $first = app(PersonAccess::class);
    expect(app(PersonAccess::class))->toBe($first)
        ->and($first->basis($caregiver, $patient->id, Scope::Bookings))->toBe(PersonBasis::Caregiver);

    DB::table('access_grants')->where('grantee_id', $caregiver->id)->where('scope', 'bookings')->update(['revoked_at' => CarbonImmutable::now()]);
    app()->forgetScopedInstances();

    expect(app(PersonAccess::class))->not->toBe($first)
        ->and(app(PersonAccess::class)->basis($caregiver, $patient->id, Scope::Bookings))->toBeNull();
});

it('answers every scope for one viewer and person with one query (decision 3)', function (): void {
    $w = pamWorld();
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);
    $access->basis($w['holder'], $w['holderP']->id, Scope::Profile); // settings warm-up on another person

    DB::enableQueryLog();
    foreach (PAM_SCOPES as $scope) {
        $access->basis($w['holder'], $w['dep']->id, Scope::from($scope));
    }
    $queries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'family_members'))->count();
    DB::disableQueryLog();

    expect($queries)->toBe(1);
});

/** A health worker with an open session for this person (plan-WP-24 decision 23). */
function pamHelper(Person $person): User
{
    $worker = HelperFixtures::worker();
    HelperFixtures::session($worker, $person);

    return $worker;
}

it('answers assisted to a health worker with an open session for exactly profile, bookings and payments, and nothing about anybody else', function (string $whom): void {
    $w = pamWorld();
    $helper = pamHelper($w[$whom]);

    expect(pamAnswers($helper, $w[$whom]))->toBe(pamExpect('assisted', ['profile', 'bookings', 'payments']))
        ->and(app(PersonAccess::class)->anyBasis($helper, $w[$whom]->id)?->value)->toBe('assisted');
    foreach (array_diff(['holderP', 'managerP', 'dep', 'moved', 'otherP'], [$whom]) as $another) {
        expect(pamAnswers($helper, $w[$another]))->toBe(pamExpect(null, []), $another);
    }
    foreach (['stranger', 'staff', 'doctor'] as $viewer) {
        expect(pamAnswers($viewer === 'doctor' ? $w['doctor']->user : $w[$viewer], $w[$whom]))->toBe(pamExpect(null, []), $viewer);
    }
})->with(['an adult' => 'managerP', 'the holder' => 'holderP', 'a child' => 'dep', 'a child with an own account' => 'moved']);

it('answers null for every scope to a health worker once the person is removed, switched off or erased, or the session is over', function (): void {
    $w = pamWorld();
    $ends = [
        'removed' => fn (Person $person) => pamRemove($person, 5),
        'removed long ago' => fn (Person $person) => pamRemove($person, 40),
        'switched off' => fn (Person $person) => DeletionFixtures::off($person, $w['holder']),
        'erased' => fn (Person $person) => DB::table('persons')->where('id', $person->id)->update(['erased_at' => CarbonImmutable::now()]),
        'the session is ended' => fn (Person $person) => DB::table('assist_sessions')->where('person_id', $person->id)
            ->update(['status' => 'closed', 'closed_by' => 'patient', 'closed_at' => CarbonImmutable::now()]),
    ];
    foreach ($ends as $why => $end) {
        $child = pamDependant($w['g'], $w['holder']);
        $helper = pamHelper($child);
        expect(pamAnswers($helper, $child)['bookings'])->toBe('assisted', $why);
        $end($child);
        expect(pamAnswers($helper, $child))->toBe(pamExpect(null, []), $why)
            ->and(app(PersonAccess::class)->anyBasis($helper, $child->id))->toBeNull()
            ->and(app(PersonAccess::class)->readableFields($helper, $child->id))->toBe([]);
    }
});

it('gives a health worker the display fields to read and none to edit, and neither resolver says yes to them', function (): void {
    $w = pamWorld();
    $helper = pamHelper($w['dep']);
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);

    expect($access->readableFields($helper, $w['dep']->id))->toBe(['display_name', 'age', 'sex'])
        ->and($access->editableFields($helper, $w['dep']->id))->toBe([]);
    foreach (PAM_SCOPES as $scope) {
        expect($access->actsFor($helper, $w['dep']->id, $scope))->toBeFalse($scope)
            ->and($access->hasShare($helper, $w['dep']->id, $scope))->toBeFalse($scope);
    }
});

it('has exactly the 13 scopes and 4 bases of decision 3 and the health worker as the fifth, each scope one plain lower-case word', function (): void {
    expect(array_map(fn (Scope $s): string => $s->value, Scope::cases()))->toBe(PAM_SCOPES)
        ->and(array_map(fn (PersonBasis $b): string => $b->value, PersonBasis::cases()))->toBe(['own', 'family_manager', 'caregiver', 'shared', 'assisted']);
    foreach (Scope::cases() as $scope) {
        expect(preg_match('/\A[a-z][a-z0-9_]*\z/', $scope->value))->toBe(1);
    }
});

it('keeps TestClock as the clock of the matrix', function (): void {
    expect(app(Clock::class))->toBeInstanceOf(TestClock::class);
});
