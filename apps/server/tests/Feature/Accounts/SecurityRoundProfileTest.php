<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * Security review RW8A-SEC, M1: an adult dependant needs the declaration of plan-WP-08 decision 13, also when an edit of
 * the birth date is what makes them one. The clock stands on 15 Jan 2027 and `accounts.own_account_age` is 16.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** @return array{0: User, 1: Person} a holder and their dependant, a child */
function srpFamily(): array
{
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');

    return [$user, PeopleFixtures::dependant(PeopleFixtures::group($holder), 'Tuni', '2020-05-01')];
}

/** Saves a birth date (Y-m-d) of $person, from the page or the app. @param array<string, mixed> $more */
function srpSave(string $side, User $user, Person $person, string $birth, array $more = []): TestResponse
{
    if ($side === 'web') {
        PeopleFixtures::web($user);

        return PeopleFixtures::form('put', "/app/people/{$person->id}/profile",
            ['birth_date' => CarbonImmutable::parse($birth)->format('d/m/Y'), 'version' => PeopleFixtures::version($person), ...$more], "/app/people/{$person->id}");
    }

    return PeopleFixtures::api('PATCH', "/api/v1/profiles/{$person->id}", ['birth_date' => $birth, ...$more],
        ['If-Match' => PeopleFixtures::version($person), ...PeopleFixtures::app($user)]);
}

/** The refusal of a save: its code (app) or its only field with the words (web). */
function srpRefused(string $side, TestResponse $answer, string $code, string $field): void
{
    $side === 'web'
        ? expect(PeopleFixtures::errors($answer))->toBe([$field => __("accounts_errors.{$code}")])
        : expect($answer->json('code'))->toBe($code);
}

function srpBirth(Person $person): string
{
    return CarbonImmutable::parse((string) $person->fresh()?->birth_date)->format('Y-m-d');
}

function srpDeclared(Person $person): int
{
    return ConsentRecord::query()->where('person_id', $person->id)
        ->whereIn('consent_document_id', DB::table('consent_documents')->where('key', 'dependant_permission')->select('id'))->count();
}

it('asks for the declaration when an edit makes a dependant an adult, on the web and the API', function (string $side): void {
    [$user, $child] = srpFamily();
    $adult = '1960-02-01';

    srpRefused($side, srpSave($side, $user, $child, $adult), 'declaration_required', 'declaration');
    srpRefused($side, srpSave($side, $user, $child, $adult, ['declaration' => false, 'versions' => ['dependant_permission' => 1]]), 'declaration_required', 'declaration');
    srpRefused($side, srpSave($side, $user, $child, $adult, ['declaration' => true]), 'consent_text_changed', 'versions');
    srpRefused($side, srpSave($side, $user, $child, $adult, ['declaration' => true, 'versions' => ['dependant_permission' => 9]]), 'consent_text_changed', 'versions');
    expect(srpBirth($child))->toBe('2020-05-01')->and(srpDeclared($child))->toBe(0);

    $saved = srpSave($side, $user, $child, $adult, ['declaration' => true, 'versions' => ['dependant_permission' => 1]]);

    $side === 'web' ? $saved->assertSessionHasNoErrors() : $saved->assertOk();
    expect(srpBirth($child))->toBe($adult)->and(srpDeclared($child))->toBe(1);
    $row = ConsentRecord::query()->where('person_id', $child->id)->orderByDesc('id')->firstOrFail();
    expect($row->only(['given_by_user_id', 'action', 'context', 'method']))->toBe(['given_by_user_id' => $user->id, 'action' => 'given', 'context' => 'dependant', 'method' => 'in_app_tick']);
    ActingFor::assertAuditedActingFor($child->id, 'consent.recorded');

    // Declared is declared: another adult birth date asks nothing more.
    $again = srpSave($side, $user, $child->refresh(), '1961-02-01');
    $side === 'web' ? $again->assertSessionHasNoErrors() : $again->assertOk();
    expect(srpBirth($child))->toBe('1961-02-01')->and(srpDeclared($child))->toBe(1);
})->with(['web', 'app']);

it('asks no declaration for a child, for a save without a new birth date, or for the own profile', function (): void {
    [$user, $child] = srpFamily();

    srpSave('app', $user, $child, '2019-05-01')->assertOk();
    srpSave('app', $user, $child->refresh(), '2019-05-01', ['name' => 'Tuni Akter', 'declaration' => true, 'versions' => ['dependant_permission' => 1]])->assertOk();
    expect(srpDeclared($child))->toBe(0);

    $own = Person::query()->where('user_id', $user->id)->sole();
    PeopleFixtures::web($user);
    PeopleFixtures::form('put', "/app/people/{$own->id}/profile", ['birth_date' => '02/03/1985', 'version' => PeopleFixtures::version($own)])->assertSessionHasNoErrors();
    expect(srpBirth($own))->toBe('1985-03-02')->and(srpDeclared($own))->toBe(0);
});

it('asks again after the declaration was withdrawn', function (): void {
    [$user, $child] = srpFamily();
    $tick = ['declaration' => true, 'versions' => ['dependant_permission' => 1]];
    srpSave('app', $user, $child, '1960-02-01', $tick)->assertOk();
    $given = (array) DB::table('consent_records')->where('person_id', $child->id)->orderByDesc('id')->first();
    DB::table('consent_records')->insert([...array_diff_key($given, ['id' => 1]), 'action' => 'withdrawn', 'recorded_at' => CarbonImmutable::now()->addMinute()]);

    srpRefused('app', srpSave('app', $user, $child->refresh(), '1961-02-01'), 'declaration_required', 'declaration');
    srpSave('app', $user, $child->refresh(), '1961-02-01', $tick)->assertOk();
});

it('gives the member page the declaration text, and only to who may change the birth date', function (): void {
    [$user, $child] = srpFamily();
    PeopleFixtures::web($user);
    [$component, $props] = PeopleFixtures::page("/app/people/{$child->id}");

    expect(AccountsPagesContract::declares($component, 'declaration'))->toBeTrue()
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['declaration'])->toMatchArray(['key' => 'dependant_permission', 'version' => 1]);

    PeopleFixtures::web(ActingFor::asCaregiver($child, ['bookings', 'act_for']));
    [, $props] = PeopleFixtures::page("/app/people/{$child->id}");
    expect($props['declaration'])->toBeNull();
});
