<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 19: acting for another person is audited. Step 1 builds the shared helper tests/Support/ActingFor.php
 * for every later work package; these cases prove the helper itself. The route cases (a caregiver's write through each
 * acting-for route leaves acting_for_person_id on its audit row) are added here by the lead in step 4.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

function afaRoles(User $user): array
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
        ->where('user_roles.user_id', $user->id)->whereNull('user_roles.revoked_at')->orderBy('roles.code')->pluck('roles.code')->all();
}

it('makes a caregiver with exactly the scopes asked, plus profile, through the real writers', function (): void {
    $owner = User::factory()->create();
    $person = Person::factory()->create(['user_id' => $owner->id, 'created_by' => $owner->id]);

    $caregiver = ActingFor::asCaregiver($person, ['bookings']);
    $access = app(PersonAccess::class);

    expect($access->basis($caregiver, $person->id, Scope::Bookings))->toBe(PersonBasis::Caregiver)
        ->and($access->basis($caregiver, $person->id, Scope::Profile))->toBe(PersonBasis::Caregiver)
        ->and($access->basis($caregiver, $person->id, Scope::Payments))->toBeNull()
        ->and(afaRoles($caregiver))->toBe(['CG', 'PAT'])
        ->and(DB::table('access_grants')->where('grantee_id', $caregiver->id)->where('source', 'caregiver_link')->whereNull('revoked_at')->count())->toBe(2);
});

it('makes a family manager of a dependant, with and without a group already', function (): void {
    $dependant = Person::factory()->dependant()->create();
    $first = ActingFor::asFamilyManager($dependant);
    $second = ActingFor::asFamilyManager($dependant->refresh());
    $access = app(PersonAccess::class);

    expect($access->basis($first, $dependant->id, Scope::Manage))->toBe(PersonBasis::FamilyManager)
        ->and($access->basis($second, $dependant->id, Scope::Manage))->toBe(PersonBasis::FamilyManager)
        ->and(afaRoles($first))->toBe(['FAD', 'PAT'])
        ->and(afaRoles($second))->toBe(['FAD', 'PAT'])
        ->and(DB::table('family_members')->where('person_id', $dependant->id)->whereNull('left_at')->count())->toBe(1);
});

it('refuses to make a family manager of a person with a login', function (): void {
    $owner = User::factory()->create();
    $person = Person::factory()->create(['user_id' => $owner->id, 'created_by' => $owner->id]);

    expect(fn () => ActingFor::asFamilyManager($person))->toThrow(LogicException::class);
});

it('passes on an audit row that carries the person and fails on one that does not', function (): void {
    $dependant = Person::factory()->dependant()->create();
    $manager = ActingFor::asFamilyManager($dependant);
    app(AuditContext::class)->setActingForPersonId(null);
    app(AuditLogger::class)->audit('helper.plain', $dependant);

    expect(fn () => ActingFor::assertAuditedActingFor($dependant->id, 'helper.plain'))->toThrow(AssertionFailedError::class);

    app(PersonAccess::class)->allows($manager, $dependant->id, Scope::Profile);
    app(AuditLogger::class)->audit('helper.acting', $dependant);

    ActingFor::assertAuditedActingFor($dependant->id, 'helper.acting');
    ActingFor::assertAuditedActingFor($dependant->id);
});

/*
 * Step 2, group B: the routes present on this branch. Every write for another person leaves only audit rows that carry
 * the person; every read of their health data leaves one access row with the right basis. The lead runs these again, with
 * the routes of the other groups added, in step 4.
 */

/** Runs $write and returns the audit rows it left. @return list<object> */
function afaRowsOf(Closure $write): array
{
    $before = DB::table('audit_logs')->pluck('id')->all();
    $write();

    return DB::table('audit_logs')->whereNotIn('id', $before)->orderBy('occurred_at')->orderBy('id')->get()->all();
}

it('carries the dependant on every audit row a family manager\'s write leaves', function (string $method, string $path, string $action): void {
    [$karim, $karimP] = PeopleFixtures::patient('Karim Ali');
    [$salma, $salmaP] = PeopleFixtures::patient('Salma Ali');
    $group = PeopleFixtures::group($karimP);
    PeopleFixtures::adult($group, $salmaP, manages: false);
    $tuni = PeopleFixtures::dependant($group, 'Tuni');
    $allergy = PersonAllergy::factory()->create(['person_id' => $tuni->id, 'recorded_by' => $karim->id]);
    $condition = PersonCondition::factory()->create(['person_id' => $tuni->id, 'recorded_by' => $karim->id]);
    $rule = PrivacyRule::factory()->create(['person_id' => $tuni->id, 'item_type' => 'consult']);
    $url = "/app/people/{$tuni->id}/".strtr($path, ['ALLERGY' => $allergy->id, 'CONDITION' => $condition->id, 'RULE' => $rule->id]);
    $form = match ($path) {
        'profile' => ['name' => 'Tuni Ali', 'birth_date' => '01/05/2020', 'sex' => 'female', 'upazila_id' => AccountsFlowsFixtures::upazila(), 'preferred_language' => 'bn', 'blood_group' => 'O+', 'version' => PeopleFixtures::version($tuni)],
        'identity' => ['address' => 'House 7, Barguna'],
        'allergies', 'allergies/ALLERGY' => ['substance' => 'Prawn', 'generic_name' => '', 'reaction' => '', 'severity' => 'mild'],
        'conditions', 'conditions/CONDITION' => ['condition' => 'Asthma', 'onset_date' => '', 'status' => 'active'],
        'sharing' => ['grants' => [$salma->id => ['profile']], 'version' => ETag::ofSet('person_sharing', [])],
        'hidden-items' => ['item_type' => 'consult', 'item_id' => strtolower((string) Str::uuid7())],
        default => [],
    };
    PeopleFixtures::web($karim, stepUp: true);

    $rows = afaRowsOf(fn () => PeopleFixtures::form($method, $url, $form)->assertStatus(303)->assertSessionHasNoErrors());

    expect(array_column($rows, 'action'))->toContain($action)
        ->and(array_values(array_unique(array_column($rows, 'acting_for_person_id'))))->toBe([$tuni->id])
        ->and(array_values(array_unique(array_column($rows, 'actor_role'))))->toBe(['FAD']);
})->with([
    'the profile' => ['put', 'profile', 'person.updated'],
    'the address' => ['put', 'identity', 'identity.saved'],
    'an allergy added' => ['post', 'allergies', 'allergy.added'],
    'an allergy changed' => ['put', 'allergies/ALLERGY', 'allergy.updated'],
    'an allergy removed' => ['delete', 'allergies/ALLERGY', 'allergy.removed'],
    'a condition added' => ['post', 'conditions', 'condition.added'],
    'a condition changed' => ['put', 'conditions/CONDITION', 'condition.updated'],
    'a condition removed' => ['delete', 'conditions/CONDITION', 'condition.removed'],
    'the sharing' => ['put', 'sharing', 'sharing.changed'],
    'an item hidden' => ['post', 'hidden-items', 'privacy_rule.hidden'],
    'an item shown again' => ['delete', 'hidden-items/RULE', 'privacy_rule.removed'],
]);

it('carries the person on what a caregiver writes: the profile with act_for, and the end of their own link', function (): void {
    [, $rahima] = PeopleFixtures::patient('Rahima Begum');
    $caregiver = ActingFor::asCaregiver($rahima, ['act_for']);
    $link = (string) DB::table('caregiver_links')->where('caregiver_user_id', $caregiver->id)->value('id');
    PeopleFixtures::web($caregiver);

    $saved = afaRowsOf(fn () => PeopleFixtures::form('put', "/app/people/{$rahima->id}/profile", ['preferred_language' => 'en', 'version' => PeopleFixtures::version($rahima)])->assertStatus(303)->assertSessionHasNoErrors());
    $ended = afaRowsOf(fn () => PeopleFixtures::form('delete', "/app/caregiver-links/{$link}")->assertStatus(303)->assertSessionHasNoErrors());

    expect(array_column($saved, 'action'))->toContain('person.updated')
        ->and(array_column($ended, 'action'))->toContain('caregiver_link.ended')
        ->and(array_values(array_unique(array_column([...$saved, ...$ended], 'acting_for_person_id'))))->toBe([$rahima->id])
        ->and(array_values(array_unique(array_column([...$saved, ...$ended], 'actor_role'))))->toBe(['CG']);
});

it('leaves one access row with the right basis for a read of health data, and none for the sharing page or the log', function (string $who, string $basis): void {
    [$karim, $karimP] = PeopleFixtures::patient('Karim Ali');
    $tuni = PeopleFixtures::dependant(PeopleFixtures::group($karimP), 'Tuni');
    PersonAllergy::factory()->create(['person_id' => $tuni->id, 'recorded_by' => $karim->id]);
    $reader = $who === 'a caregiver' ? ActingFor::asCaregiver($tuni, ['prescriptions']) : $karim;
    if ($who === 'an adult with a share') {
        [$reader, $readerP] = PeopleFixtures::patient('Salma Ali');
        PeopleFixtures::adult(FamilyGroup::query()->where('holder_user_id', $karim->id)->sole(), $readerP, manages: false);
        PeopleFixtures::share($tuni, $reader, ['profile', 'prescriptions']);
    }
    PeopleFixtures::web($reader);

    PeopleFixtures::visit("/app/people/{$tuni->id}")->assertOk();
    if ($who === 'a family manager') {
        PeopleFixtures::visit("/app/people/{$tuni->id}/sharing")->assertOk();
        PeopleFixtures::visit('/app/account/access-log')->assertOk();
    }

    $rows = DB::table('access_logs')->get();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->basis)->toBe($basis)->and($rows[0]->user_id)->toBe($reader->id)->and($rows[0]->person_id)->toBe($tuni->id);
})->with([
    'a family manager' => ['a family manager', 'acting_for'],
    'a caregiver' => ['a caregiver', 'acting_for'],
    'an adult with a share' => ['an adult with a share', 'share'],
]);
