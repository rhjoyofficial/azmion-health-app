<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;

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
