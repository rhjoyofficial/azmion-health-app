<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Core\Auth\KindRoutedDisplayName;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\ShortAuditActorLabels;
use App\Models\User;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The display-name contract (shared base of WP-08 and WP-09, piece 3; plan-WP-09 decision 49 and review R9,
 * plan-WP-08 decision 45). Two contracts, ONE class behind both: `AccountDisplayName` (the name a page shows for
 * the signed-in account) and `AuditActorLabels` (the names in an audit trail) both resolve to
 * `KindRoutedDisplayName`. It sends each user to the resolver tagged for the user's account kind. A module adds a
 * kind with the tag; it never binds either contract. So no provider can take another kind's names away by booting
 * later: that is what this test holds, after every provider of the app has booted.
 */

/** A resolver for one kind that names the users it is given and notes each call. */
function displayNamesFake(string $kind, array $names): DisplayNamesForKind
{
    return new class($kind, $names) implements DisplayNamesForKind
    {
        /** @var list<list<string>> */
        public array $calls = [];

        /** @param array<string, string> $names */
        public function __construct(private readonly string $kind, private readonly array $names) {}

        public function kind(): string
        {
            return $this->kind;
        }

        public function namesFor(array $userIds): array
        {
            $this->calls[] = $userIds;

            return array_intersect_key($this->names, array_flip($userIds));
        }
    };
}

/** Registers $resolver the way a module provider does: an instance, and the tag. */
function displayNamesRegister(DisplayNamesForKind $resolver, ?Container $container = null): void
{
    $container ??= app();
    $key = 'test.display_names.'.$resolver->kind().'.'.Str::random(6);
    $container->instance($key, $resolver);
    $container->tag([$key], DisplayNamesForKind::TAG);
}

/**
 * The router over exactly these resolvers and no others. The routing tests use it, so they hold on every branch,
 * whatever kinds the modules of that branch have registered in the app.
 */
function displayNamesRouter(DisplayNamesForKind ...$resolvers): KindRoutedDisplayName
{
    $container = new Container;
    foreach ($resolvers as $resolver) {
        displayNamesRegister($resolver, $container);
    }

    return new KindRoutedDisplayName($container);
}

/** @return list<array{user_id: string, role: string|null}> */
function displayNamesActors(User ...$users): array
{
    return array_map(fn (User $user): array => ['user_id' => $user->id, 'role' => null], array_values($users));
}

it('is the one class behind both contracts after every provider has booted', function (): void {
    expect(app(AccountDisplayName::class))->toBeInstanceOf(KindRoutedDisplayName::class)
        ->and(app(AuditActorLabels::class))->toBeInstanceOf(KindRoutedDisplayName::class)
        ->and(app(AuditActorLabels::class))->toBe(app(AccountDisplayName::class))
        ->and(DisplayNamesForKind::TAG)->toBe('core.display_names_for_kind');
});

it('falls back to the masked phone on a page and the short id in a trail, for a kind nobody names', function (): void {
    $doctor = User::factory()->kind('doctor')->withPhone('+8801712345678')->create();
    $noPhone = User::factory()->kind('doctor')->create();

    $router = displayNamesRouter(displayNamesFake('patient', [$doctor->id => 'Wrong kind']));

    expect($router->for($doctor))->toBe('*******678')
        ->and($router->for($noPhone))->toBe('')
        ->and($router->labels(displayNamesActors($doctor, $noPhone)))
        ->toBe([ShortAuditActorLabels::short($doctor->id), ShortAuditActorLabels::short($noPhone->id)]);
});

it('asks no query for a trail when no kind has a resolver', function (): void {
    $user = User::factory()->create();
    $labels = displayNamesRouter();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $out = $labels->labels(displayNamesActors($user));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($out)->toBe([ShortAuditActorLabels::short($user->id)])
        ->and($queries)->toBe([]);
});

it('still answers for a kind another provider registered, in the real app after every provider has booted (R9)', function (): void {
    $patient = User::factory()->kind('patient')->withPhone('+8801712345678')->create();
    $staff = User::factory()->kind('staff')->withPhone('+8801812345678')->create();

    // Two "modules" register one kind each, in turn, as WP-08 (patient) and WP-09 (staff) do.
    displayNamesRegister(displayNamesFake('patient', [$patient->id => 'Rahima Begum']));
    expect(app(AccountDisplayName::class)->for($patient))->toBe('Rahima Begum');

    displayNamesRegister(displayNamesFake('staff', [$staff->id => 'Karim Uddin']));

    // The second kind took nothing from the first, on a page and in a trail.
    expect(app(AccountDisplayName::class)->for($patient))->toBe('Rahima Begum')
        ->and(app(AccountDisplayName::class)->for($staff))->toBe('Karim Uddin')
        ->and(app(AuditActorLabels::class)->labels(displayNamesActors($staff, $patient)))->toBe(['Karim Uddin', 'Rahima Begum'])
        // Still the one class: registering a kind rebinds nothing.
        ->and(app(AccountDisplayName::class))->toBeInstanceOf(KindRoutedDisplayName::class)
        ->and(app(AuditActorLabels::class))->toBeInstanceOf(KindRoutedDisplayName::class);
});

it('keeps the fallback of a kind with no resolver while other kinds have one', function (): void {
    $patient = User::factory()->kind('patient')->create();
    $partner = User::factory()->kind('partner')->withPhone('+8801912345123')->create();
    $router = displayNamesRouter(displayNamesFake('patient', [$patient->id => 'Rahima Begum']), displayNamesFake('staff', []));

    expect($router->for($partner))->toBe('*******123')
        ->and($router->labels(displayNamesActors($partner, $patient)))->toBe([ShortAuditActorLabels::short($partner->id), 'Rahima Begum']);
});

it('gives each resolver only the users of its kind, once per page, whatever the page size (no N+1)', function (): void {
    $patients = User::factory()->count(4)->kind('patient')->create();
    $staff = User::factory()->count(3)->kind('staff')->create();
    $doctor = User::factory()->kind('doctor')->create();
    $patientNames = displayNamesFake('patient', $patients->mapWithKeys(fn (User $user, int $i): array => [$user->id => "Patient {$i}"])->all());
    $staffNames = displayNamesFake('staff', $staff->mapWithKeys(fn (User $user, int $i): array => [$user->id => "Staff {$i}"])->all());
    $router = displayNamesRouter($patientNames, $staffNames);
    // The same people act many times on one page.
    $actors = displayNamesActors(...$patients, ...$staff, ...[$doctor], ...$patients, ...$staff);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $labels = $router->labels($actors);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($labels)->toHaveCount(15)
        ->and(array_slice($labels, 0, 8))->toBe(['Patient 0', 'Patient 1', 'Patient 2', 'Patient 3', 'Staff 0', 'Staff 1', 'Staff 2', ShortAuditActorLabels::short($doctor->id)])
        ->and(array_slice($labels, 8))->toBe(['Patient 0', 'Patient 1', 'Patient 2', 'Patient 3', 'Staff 0', 'Staff 1', 'Staff 2'])
        // One question per kind, with each id once.
        ->and($patientNames->calls)->toHaveCount(1)
        ->and($patientNames->calls[0])->toEqualCanonicalizing($patients->pluck('id')->all())
        ->and($staffNames->calls)->toHaveCount(1)
        ->and($staffNames->calls[0])->toEqualCanonicalizing($staff->pluck('id')->all())
        // And one query of its own (the account kinds of the page), not one per actor.
        ->and($queries)->toHaveCount(1);
});

it('asks the resolver of the account\'s own kind for a page name, with no query of its own', function (): void {
    $patient = User::factory()->kind('patient')->create();
    $patientNames = displayNamesFake('patient', [$patient->id => 'Rahima Begum']);
    $staffNames = displayNamesFake('staff', [$patient->id => 'Wrong kind']);
    $router = displayNamesRouter($patientNames, $staffNames);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $name = $router->for($patient);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($name)->toBe('Rahima Begum')
        ->and($patientNames->calls)->toBe([[$patient->id]])
        ->and($staffNames->calls)->toBe([])
        ->and($queries)->toBe([]);
});

it('keeps the fallback when the resolver has no name, or an empty one, for a user', function (): void {
    $named = User::factory()->kind('patient')->create();
    $blank = User::factory()->kind('patient')->withPhone('+8801712345678')->create();
    $unknown = User::factory()->kind('patient')->withPhone('+8801712345999')->create();
    $router = displayNamesRouter(displayNamesFake('patient', [$named->id => 'Rahima Begum', $blank->id => '  ']));

    expect($router->for($blank))->toBe('*******678')
        ->and($router->for($unknown))->toBe('*******999')
        ->and($router->labels(displayNamesActors($blank, $named, $unknown)))
        ->toBe([ShortAuditActorLabels::short($blank->id), 'Rahima Begum', ShortAuditActorLabels::short($unknown->id)]);
});

it('takes from a resolver only the names of users of its own kind, whatever else it answers', function (): void {
    $staff = User::factory()->kind('staff')->create();
    $doctor = User::factory()->kind('doctor')->create();
    $patient = User::factory()->kind('patient')->create();
    // A resolver that answers for users it was never asked about: another kind's, and a kind nobody names.
    $greedy = new class([$staff->id => 'Staff Karim', $doctor->id => 'Not a staff name', $patient->id => 'Not a staff name']) implements DisplayNamesForKind
    {
        /** @param array<string, string> $names */
        public function __construct(private readonly array $names) {}

        public function kind(): string
        {
            return 'staff';
        }

        public function namesFor(array $userIds): array
        {
            return $this->names;
        }
    };
    $router = displayNamesRouter(displayNamesFake('patient', [$patient->id => 'Rahima Begum']), $greedy);

    // The same whichever kind is asked first.
    expect($router->labels(displayNamesActors($staff, $doctor, $patient)))->toBe(['Staff Karim', ShortAuditActorLabels::short($doctor->id), 'Rahima Begum'])
        ->and($router->labels(displayNamesActors($patient, $doctor, $staff)))->toBe(['Rahima Begum', ShortAuditActorLabels::short($doctor->id), 'Staff Karim']);
});

it('labels an actor whose account is gone, or whose id is not an id, with the short id', function (): void {
    $router = displayNamesRouter(displayNamesFake('patient', []));
    $gone = (string) Str::uuid7();

    expect($router->labels([
        ['user_id' => $gone, 'role' => null],
        ['user_id' => 'not-a-uuid', 'role' => 'ROLE-01'],
    ]))->toBe([ShortAuditActorLabels::short($gone), ShortAuditActorLabels::short('not-a-uuid')])
        ->and($router->labels([]))->toBe([]);
});

it('has at most one resolver for a kind in the app, so the order of providers never picks the names', function (): void {
    $kinds = [];
    foreach (app()->tagged(DisplayNamesForKind::TAG) as $resolver) {
        expect($resolver)->toBeInstanceOf(DisplayNamesForKind::class);
        $kinds[] = $resolver->kind();
    }

    expect($kinds)->toBe(array_values(array_unique($kinds)))
        ->and(array_diff($kinds, ['patient', 'doctor', 'partner', 'staff']))->toBe([]);
});

it('lets a resolver registered later for the same kind answer (a test may put a fake over a module\'s resolver)', function (): void {
    $patient = User::factory()->kind('patient')->create();
    $router = displayNamesRouter(displayNamesFake('patient', [$patient->id => 'First']), displayNamesFake('patient', [$patient->id => 'Second']));

    expect($router->for($patient))->toBe('Second')
        ->and($router->labels(displayNamesActors($patient)))->toBe(['Second']);
});
