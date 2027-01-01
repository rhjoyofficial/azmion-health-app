<?php

declare(strict_types=1);

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Policies\DataRightsRequestPolicy;
use App\Modules\Accounts\Policies\LegalHoldPolicy;
use App\Modules\Accounts\Policies\PhoneChangeRequestPolicy;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\MoveDeciders;
use App\Modules\Admin\Policies\SettingDefinitionPolicy;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use App\Modules\Doctors\Policies\DoctorApplicationPolicy;
use App\Modules\Doctors\Policies\DutyShiftPolicy;
use App\Modules\Doctors\Policies\SchedulePolicy;
use App\Modules\Education\Policies\HealthVideoPolicy;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Payments\Policies\DoctorFeeOfferPolicy;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Policies\VaultItemPolicy;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Holding a key is necessary, never enough (plan-WP-08 decision 40, plan-WP-09 decision 55): a record Policy denies a role
 * it has no scope rule for, also when that role was given the key. Each Policy is run against EVERY role of the catalogue
 * with a login that is not in its own rules, with the key given by raw SQL: every method that checks the key answers no.
 *
 * A later WP adds its record Policies to policyScopeRows(). The last case fails when one is forgotten.
 */

/** Policies that decide about no patient record, so no role has a scope in them, each with its reason. */
const POLICY_SCOPE_NO_RECORDS = [
    SettingDefinitionPolicy::class => 'a setting names the key that edits it (plan-WP-09 decision 7); SettingsService asks it again',
    // WP-11: rows about doctors and their duty, none about a patient. Staff go by the key and by being staff (DoctorRows::staffHolds).
    CredentialFilePolicy::class => 'a file of a doctor: the own one, or staff with a reviewer key (plan-WP-11 decision 14)',
    DoctorAdminPolicy::class => 'the doctor pages of the admin panel: staff with the key of the page or the tab (plan-WP-11 decision 52)',
    DoctorApplicationPolicy::class => 'the own application of a login; no role and no key is asked (plan-WP-11 decision 4)',
    DoctorFeeOfferPolicy::class => 'the own side of a fee offer only: no staff member passes it, staff go through the key on their route (plan-WP-11 decision 30)',
    DutyShiftPolicy::class => 'the roster: staff with the key, or an own seat (plan-WP-11 decisions 42 and 45)',
    SchedulePolicy::class => 'the times of a doctor: the own ones, or staff with the key (plan-WP-11 decisions 35 and 39)',
    // WP-23: general films, about no patient. VideoPolicyTest runs it for each role.
    HealthVideoPolicy::class => 'health videos: the own ones of a doctor, or staff with the key (plan-WP-23 "Routes")',
];

/**
 * Policy class => [its key, the roles it has a rule for, its methods and what each gets, and what another role may by a key of its own].
 *
 * @return array<class-string, array{0: string, 1: list<string>, 2: array<string, Closure(User): list<mixed>>, 3?: list<string>}>
 */
function policyScopeRows(): array
{
    $request = static fn (User $user): array => [$user, DataRightsRequest::factory()->create(['assigned_to' => $user->id])];
    $hold = static fn (User $user): array => [$user, LegalHold::factory()->create()];
    $move = static fn (User $user): array => [$user, PhoneChangeRequest::factory()->support()->create()];
    $item = static fn (User $user): array => [$user, VaultItem::factory()->create()];
    $booking = static fn (User $user): array => [$user, Booking::factory()->create()];
    $user = static fn (User $user): array => [$user];

    return [
        DataRightsRequestPolicy::class => [DataRequests::PROCESS, ['OPS', 'ADM', 'DOC', 'ML'], ['viewAny' => $user, 'view' => $request, 'update' => $request, 'create' => $user, 'accept' => $request, 'undoAccept' => $request, 'noticeAgain' => $request]],
        // `view`, `change` and `readAsDoctor` ask whose booking it is: here it is a stranger's. `actForDoctor` asks for a key of its own (test below), the two of the form for `booking.intake.read` (BoardTest).
        BookingPolicy::class => [BookingPermissions::READ_OFFICE, ['OPS', 'FIN'], ['view' => $booking, 'change' => $booking, 'readAsDoctor' => $booking, 'actForDoctor' => $booking, 'readFormOfShift' => $booking, 'readFormAsLead' => $booking, 'readOffice' => $user, 'changeAsOffice' => $booking], ['ML readFormAsLead']],
        LegalHoldPolicy::class => [LegalHoldPolicy::KEY, ['ADM'], ['viewAny' => $user, 'create' => $user, 'release' => $hold]],
        // `object` asks for no key: it is the owner's own, and none of these roles owns the account that would be moved.
        PhoneChangeRequestPolicy::class => [MoveDeciders::KEY, ['OPS', 'ADM'], ['object' => $move, 'decide' => $move]],
        // The patient side has the key too, and asks VaultAccess: this Policy is the doctor's door only.
        VaultItemPolicy::class => [VaultItemPolicy::KEY, ['DOC'], ['viewAsDoctor' => $item]],
    ];
}

it('denies every role without a scope rule, whatever key it holds', function (string $policy): void {
    AccessFixtures::boot();
    [$key, $ruled, $methods] = policyScopeRows()[$policy];
    $byAnotherKey = policyScopeRows()[$policy][3] ?? [];
    /** @var list<string> $others */
    $others = DB::table('roles')->where('has_login', true)->whereNotIn('code', $ruled)->orderBy('code')->pluck('code')->all();
    // The guards of the role editor would refuse most of these grants: that is the first wall, this test is the second.
    DB::statement('ALTER TABLE role_permissions DISABLE TRIGGER USER');
    DB::insert('INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r, permissions p WHERE p.key = ? ON CONFLICT DO NOTHING', [$key]);
    DB::statement('ALTER TABLE role_permissions ENABLE TRIGGER USER');
    app(PermissionSet::class)->flush();
    $wrong = [];

    foreach ($others as $role) {
        $user = FactorsFixtures::user([$role]);
        expect($user->can($key))->toBeTrue("the test could not give {$key} to {$role}");
        foreach ($methods as $method => $arguments) {
            $answer = app($policy)->{$method}(...$arguments($user));
            if ($answer instanceof Response ? $answer->allowed() : $answer !== false) {
                $wrong[] = "{$role} {$method}";
            }
        }
    }

    expect($others)->not->toBe([])->and($wrong)->toBe($byAnotherKey);
})->with(array_keys(policyScopeRows()));

it('lets an admin with the key accept a deletion or undo it, and no other role, whatever keys it holds (CR-28)', function (): void {
    AccessFixtures::boot();
    DB::statement('ALTER TABLE role_permissions DISABLE TRIGGER USER');
    DB::insert('INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r, permissions p WHERE r.has_login AND p.key IN (?, ?) ON CONFLICT DO NOTHING',
        [DataRequests::PROCESS, 'accounts.deletion.accept']);
    DB::statement('ALTER TABLE role_permissions ENABLE TRIGGER USER');
    app(PermissionSet::class)->flush();
    $allowed = [];

    foreach (DB::table('roles')->where('has_login', true)->orderBy('code')->pluck('code') as $role) {
        $user = FactorsFixtures::user([(string) $role]);
        $request = DataRightsRequest::factory()->create(['type' => 'deletion', 'assigned_to' => $user->id]);
        foreach (['accept', 'noticeAgain', 'undoAccept'] as $method) {
            if (app(DataRightsRequestPolicy::class)->{$method}($user, $request)->allowed()) {
                $allowed[] = "{$role} {$method}";
            }
        }
    }

    expect($allowed)->toBe(['ADM accept', 'ADM noticeAgain', 'ADM undoAccept']);

    DB::statement('ALTER TABLE role_permissions DISABLE TRIGGER USER');
    DB::delete("DELETE FROM role_permissions WHERE permission_id = (SELECT id FROM permissions WHERE key = 'accounts.deletion.accept')");
    DB::statement('ALTER TABLE role_permissions ENABLE TRIGGER USER');
    app(PermissionSet::class)->flush();
    $admin = FactorsFixtures::user(['ADM']);
    $request = DataRightsRequest::factory()->create(['type' => 'deletion']);
    expect(app(DataRightsRequestPolicy::class)->accept($admin, $request)->allowed())->toBeFalse()
        ->and(app(DataRightsRequestPolicy::class)->noticeAgain($admin, $request)->allowed())->toBeFalse()
        ->and(app(DataRightsRequestPolicy::class)->undoAccept($admin, $request)->allowed())->toBeFalse();
});

it('lets only operations act for a doctor who cannot come, whatever role was given the key (plan-WP-19 decision 14)', function (): void {
    AccessFixtures::boot();
    DB::statement('ALTER TABLE role_permissions DISABLE TRIGGER USER');
    DB::insert('INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r, permissions p WHERE r.has_login AND p.key = ? ON CONFLICT DO NOTHING', [BookingPermissions::DOCTOR_OUT]);
    DB::statement('ALTER TABLE role_permissions ENABLE TRIGGER USER');
    app(PermissionSet::class)->flush();
    $booking = Booking::factory()->create();
    $may = [];

    foreach (DB::table('roles')->where('has_login', true)->orderBy('code')->pluck('code') as $role) {
        if (app(BookingPolicy::class)->actForDoctor(FactorsFixtures::user([(string) $role]), $booking)->allowed()) {
            $may[] = $role;
        }
    }

    // A doctor passes as the doctor of this booking or as the supervisor of a running shift, never by the role: DoctorOut tests.
    expect($may)->toBe(['OPS']);
});

it('names only operations and admin as deciders of a number move, whatever role was given the key (decision 37)', function (): void {
    AccessFixtures::boot();
    DB::statement('ALTER TABLE role_permissions DISABLE TRIGGER USER');
    DB::insert('INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r, permissions p WHERE r.has_login AND p.key = ? ON CONFLICT DO NOTHING', [MoveDeciders::KEY]);
    DB::statement('ALTER TABLE role_permissions ENABLE TRIGGER USER');
    app(PermissionSet::class)->flush();
    $may = [];

    foreach (DB::table('roles')->where('has_login', true)->orderBy('code')->pluck('code') as $role) {
        if (MoveDeciders::mayDecide(FactorsFixtures::user([(string) $role])->id)) {
            $may[] = $role;
        }
    }

    expect($may)->toBe(['ADM', 'OPS']);
});

it('holds every method of every record Policy of the modules', function (): void {
    $found = [];
    foreach (glob(app_path('Modules/*/Policies/*.php')) ?: [] as $file) {
        $class = 'App\\Modules\\'.basename(dirname($file, 2)).'\\Policies\\'.basename($file, '.php');
        if (! array_key_exists($class, POLICY_SCOPE_NO_RECORDS) && is_subclass_of($class, BasePolicy::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $own = array_filter((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC),
                fn (ReflectionMethod $method): bool => $method->class === $class && ! $method->isConstructor() && in_array((string) $method->getReturnType(), ['bool', Response::class], true));
            $found[$class] = array_values(array_map(fn (ReflectionMethod $method): string => $method->name, $own));
        }
    }
    $listed = array_map(fn (array $row): array => array_keys($row[2]), policyScopeRows());
    ksort($found);
    ksort($listed);

    expect($found)->toBe($listed);
});
