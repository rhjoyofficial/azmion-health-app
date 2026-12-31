<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\KeepDependant;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\DataRequestRows;
use App\Modules\Accounts\Support\SwitchedOff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 51 (CR-28), part F1: "Keep the record of {name}" for a dependant who is switched off, and what the
 * managers see on "My data rights" meanwhile. Any managing adult keeps the record alone, without a step-up, until it is gone.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->holder, $this->holderPerson, $this->group, $this->child] = RightsFixtures::family();
    [$this->aunt, $this->auntPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($this->group, $this->auntPerson);
});

function kdKeep(User $who, DataRightsRequest $request): TestResponse
{
    PeopleFixtures::web($who);

    return PeopleFixtures::form('post', "/app/data-requests/{$request->id}/keep", [], '/app/account/data-rights');
}

/** The rows that must be the same after a keep as before the accept. */
function kdRows(): string
{
    return implode('|', array_map(fn (string $table): string => (string) DB::table($table)
        ->selectRaw("coalesce(string_agg(to_jsonb({$table}.*)::text, '|' ORDER BY to_jsonb({$table}.*)::text), '') AS line")->value('line'),
        ['persons', 'users', 'family_groups', 'family_members', 'caregiver_links', 'access_grants', 'user_roles', 'privacy_rules', 'consent_records', 'files', 'deletion_logs']));
}

/** @return array<string, mixed> the row of this request on the page of $who */
function kdRow(User $who, DataRightsRequest $request): array
{
    PeopleFixtures::web($who);
    [$component, $props] = PeopleFixtures::page('/app/account/data-rights');
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([]);

    return array_values(array_filter($props['requests']['data'], fn (array $row): bool => $row['requestId'] === $request->id))[0] ?? [];
}

it('lets any managing adult keep the record alone, also against the one who asked, and gives it back as it was', function (string $side): void {
    PeopleFixtures::share($this->child, PeopleFixtures::patient('An Uncle')[0], ['prescriptions']);
    $headers = PeopleFixtures::app($this->aunt); // a sign-in writes its time on the login
    // The accept itself leaves all of these as they are (DeletionAcceptTest); the admin of the fixture is a login more.
    $request = DeletionFixtures::off($this->child, $this->holder);
    $before = kdRows();

    if ($side === 'web') {
        kdKeep($this->aunt, $request)->assertStatus(303)->assertRedirect('/app/account/data-rights')->assertSessionHasNoErrors();
    } else {
        PeopleFixtures::api('post', "/api/v1/data-requests/{$request->id}/keep", [], $headers)
            ->assertOk()->assertJsonPath('id', $request->id)->assertJsonPath('status', 'cancelled')->assertJsonPath('erase_after', null);
    }
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect($request->refresh()->status)->toBe('cancelled')
        ->and($request->closed_at)->not->toBeNull()
        ->and(kdRows())->toBe($before)
        ->and(app(SwitchedOff::class)->isOff($this->child->id))->toBeFalse();
    PeopleFixtures::web($this->holder);
    PeopleFixtures::visit("/app/people/{$this->child->id}")->assertOk();

    $audits = AccessFixtures::audits('deletion.kept');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($request->id)
        ->and($audits[0]->actor_user_id)->toBe($this->aunt->id)
        ->and($audits[0]->reason)->toBeNull();
    // Every manager hears it with the name, also the one who pressed; in the app, not in a text.
    foreach ([$this->holder, $this->aunt] as $manager) {
        expect(AccessFixtures::notices($manager, 'accounts.dependant_deletion_kept'))->toBe(1)
            ->and(AccessFixtures::texts((string) $manager->phone_enc, 'accounts.dependant_deletion_kept'))->toBe([]);
    }
})->with(['web', 'the app']);

it('works until the record is gone: on the last day, after it, and while the end is held up', function (string $case): void {
    $request = DeletionFixtures::off($this->child, $this->holder, $case === 'held up' ? ['stopped_at' => CarbonImmutable::now(), 'stopped_by' => 'failed'] : []);
    $this->clock->advance($case === 'on the last day' ? '60 days' : '75 days');

    kdKeep($this->holder, $request)->assertSessionHasNoErrors();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect($request->refresh()->status)->toBe('cancelled');
})->with(['on the last day', 'after it', 'held up']);

it('is not found by anybody else, and changes nothing', function (string $who): void {
    $request = DeletionFixtures::off($this->child, $this->holder);
    if ($who === 'an adult without the manage right') {
        PeopleFixtures::adult($this->group, PeopleFixtures::patient('Karim')[1], manages: false);
    }
    $caller = match ($who) {
        'a stranger' => PeopleFixtures::patient('A Stranger')[0],
        'an adult without the manage right' => User::query()->findOrFail(Person::query()->where('display_name', 'Karim')->sole()->user_id),
        'a caregiver of the child' => RightsFixtures::caregiver($this->child),
        'the manager of another family' => RightsFixtures::family()[0],
        'the person who shared' => tap(PeopleFixtures::patient('An Uncle')[0], fn (User $uncle) => PeopleFixtures::share($this->child, $uncle, ['prescriptions'])),
    };
    $headers = PeopleFixtures::app($caller); // a sign-in writes its time on the login
    $before = kdRows();

    kdKeep($caller, $request)->assertNotFound();
    PeopleFixtures::api('post', "/api/v1/data-requests/{$request->id}/keep", [], $headers)->assertNotFound();

    expect($request->refresh()->status)->toBe('switched_off')
        ->and(kdRows())->toBe($before)
        ->and(AccessFixtures::audits('deletion.kept'))->toBe([]);
})->with(['a stranger', 'an adult without the manage right', 'a caregiver of the child', 'the manager of another family', 'the person who shared']);

it('keeps no removed dependant and no adult: the family of the first contacts us, the second has the sign-in gate', function (): void {
    $removed = PeopleFixtures::dependant($this->group, 'Rafi');
    DB::table('family_members')->where('person_id', $removed->id)->update(['left_at' => CarbonImmutable::now()->subDays(40), 'joined_at' => CarbonImmutable::now()->subDays(50)]);
    DB::table('persons')->where('id', $removed->id)->update(['deleted_at' => CarbonImmutable::now()->subDays(40)]);
    $first = DeletionFixtures::off($removed, AccessFixtures::staff(['OPS'], 'Ops One'), ['origin' => 'operations']);
    $second = DeletionFixtures::off($this->auntPerson, $this->aunt);

    foreach ([$first, $second] as $request) {
        kdKeep($this->holder, $request)->assertNotFound();
        expect($request->refresh()->status)->toBe('switched_off');
    }
    expect(fn () => app(KeepDependant::class)->handle($this->aunt->refresh(), $second->id))->toThrow(NotFoundHttpException::class)
        ->and($second->refresh()->status)->toBe('switched_off');
});

it('says what happened to whoever presses on an old page', function (string $status, string $code): void {
    $request = DeletionFixtures::asked($this->child, $this->holder, ['status' => $status]);

    PeopleFixtures::api('post', "/api/v1/data-requests/{$request->id}/keep", [], PeopleFixtures::app($this->aunt))->assertStatus(409)->assertJsonPath('code', $code);
    kdKeep($this->aunt, $request)->assertRedirect('/app/account/data-rights')->assertSessionHasErrors('form');

    expect($request->refresh()->status)->toBe($status);
})->with([['cancelled', 'data_request_closed'], ['in_progress', 'request_step_not_open']]);

it('answers 404 for a request that is not there', function (): void {
    PeopleFixtures::web($this->holder);

    foreach (['01900000-0000-7000-8000-000000000001', 'x'] as $id) {
        PeopleFixtures::form('post', "/app/data-requests/{$id}/keep", [], '/app/account/data-rights')->assertNotFound();
    }
});

/* What the managers see meanwhile. */

it('shows the managers the deletion with the last day to come back and the way to keep, and nothing else about the child', function (): void {
    $done = DataRightsRequest::factory()->create(['person_id' => $this->child->id, 'requested_by' => $this->holder->id, 'type' => 'correction', 'status' => 'in_progress', 'details_enc' => 'Wrong name']);
    $request = DeletionFixtures::off($this->child, $this->holder);

    foreach ([$this->holder, $this->aunt] as $manager) {
        $row = kdRow($manager, $request);
        expect($row['status'])->toBe('switched_off')
            ->and($row['person'])->toBe(['personId' => $this->child->id, 'name' => 'Tuni'])
            ->and($row['cancelUrl'])->toBeNull()
            ->and($row['downloadUrl'])->toBeNull()
            ->and($row['switchedOff'])->toBe(['eraseAfter' => '2027-03-16T17:59:59Z', 'datePassed' => false, 'keepUrl' => "/app/data-requests/{$request->id}/keep"])
            ->and(kdRow($manager, $done))->toBe([]);
        [, $props] = PeopleFixtures::page('/app/account/data-rights');
        expect(array_column($props['people'], 'personId'))->not->toContain($this->child->id);
    }
    PeopleFixtures::web(PeopleFixtures::patient('A Stranger')[0]);
    expect(PeopleFixtures::page('/app/account/data-rights')[1]['requests']['data'])->toBe([]);

    app(KeepDependant::class)->handle($this->holder, $request->id);
    expect(kdRow($this->aunt, $request)['switchedOff'])->toBeNull()
        ->and(kdRow($this->aunt, $done)['cancelUrl'])->toBe("/app/data-requests/{$done->id}/cancel");
});

it('lists in the app the accepted deletion of the child and nothing else, to its managers alone', function (): void {
    DataRightsRequest::factory()->create(['person_id' => $this->child->id, 'requested_by' => $this->holder->id, 'type' => 'correction', 'status' => 'in_progress', 'details_enc' => 'Wrong name']);
    $request = DeletionFixtures::off($this->child, $this->holder);
    $url = "/api/v1/profiles/{$this->child->id}/data-requests";

    $rows = PeopleFixtures::api('get', $url, [], PeopleFixtures::app($this->aunt))->assertOk()->json('data');
    expect(array_column($rows, 'id'))->toBe([$request->id])->and($rows[0]['erase_after'])->toBe('2027-03-16T17:59:59Z');
    PeopleFixtures::api('get', $url, [], PeopleFixtures::app(PeopleFixtures::patient('A Stranger')[0]))->assertNotFound();
});

it('counts the last day itself: the date has passed only from the day after', function (): void {
    $request = DeletionFixtures::off($this->child, $this->holder);

    $this->clock->advance('60 days'); // 16 Mar 2027, noon in Dhaka: the last day
    expect(kdRow($this->holder, $request)['switchedOff'])->toMatchArray(['eraseAfter' => '2027-03-16T17:59:59Z', 'datePassed' => false]);
    $this->clock->advance('12 hours'); // midnight: the day after
    expect(kdRow($this->holder, $request)['switchedOff'])->toMatchArray(['eraseAfter' => '2027-03-16T17:59:59Z', 'datePassed' => true]);
});

it('gives the app the date only while the person is switched off', function (): void {
    $request = DeletionFixtures::off($this->child, $this->holder);
    $rows = fn (): array => app(DataRequestRows::class)->forApi($request->refresh(), $this->holder);

    expect($rows())->toMatchArray(['status' => 'switched_off', 'erase_after' => '2027-03-16T17:59:59Z']);
    app(KeepDependant::class)->handle($this->holder, $request->id);
    expect($rows())->toMatchArray(['status' => 'cancelled', 'erase_after' => null]);
});

it('stops a switched-off deletion through "Keep" alone: a cancel answers 409 to a manager and 404 to a stranger', function (): void {
    $request = DeletionFixtures::off($this->child, $this->holder);
    $other = DataRightsRequest::factory()->create(['person_id' => $this->child->id, 'requested_by' => $this->holder->id, 'type' => 'correction', 'status' => 'in_progress', 'details_enc' => 'Wrong name']);
    $stranger = PeopleFixtures::patient('A Stranger')[0];

    foreach ([$request, $other] as $row) {
        PeopleFixtures::api('post', "/api/v1/me/data-requests/{$row->id}/cancel", [], PeopleFixtures::app($this->aunt))
            ->assertStatus(409)->assertJsonPath('code', 'request_switched_off');
        PeopleFixtures::api('post', "/api/v1/me/data-requests/{$row->id}/cancel", [], PeopleFixtures::app($stranger))->assertNotFound();
    }
    PeopleFixtures::web($this->holder);
    PeopleFixtures::form('post', "/app/data-requests/{$request->id}/cancel", [], '/app/account/data-rights')->assertSessionHasErrors('form');

    expect([$request->refresh()->status, $other->refresh()->status])->toBe(['switched_off', 'in_progress']);
});

/* Before a deletion is asked for. */

it('names on the own person the dependants nobody else could keep, and the days of the wait', function (): void {
    $sole = function (User $who): array {
        PeopleFixtures::web($who);
        [$component, $props] = PeopleFixtures::page('/app/account/data-rights');
        expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
            ->and($props['deletionWaitDays'])->toBe(60)->and($props['copyDays'])->toBe(35)
            ->and(array_filter(array_slice($props['people'], 1), fn (array $person): bool => array_key_exists('soleManagerOf', $person)))->toBe([]);

        return $props['people'][0]['soleManagerOf'];
    };
    // Two managers: either could keep the child.
    expect($sole($this->holder))->toBe([])->and($sole($this->aunt))->toBe([]);

    // The aunt is switched off: only the holder is left, for the child in use and for the one who waits.
    $second = PeopleFixtures::dependant($this->group, 'Rafi');
    DeletionFixtures::off($second, $this->holder);
    $aunt = DeletionFixtures::off($this->auntPerson, $this->aunt);
    expect($sole($this->holder))->toBe(['Rafi', 'Tuni']);

    // Another person, of a family of their own, sees nothing of it.
    expect($sole(PeopleFixtures::patient('A Stranger')[0]))->toBe([])->and($aunt->refresh()->status)->toBe('switched_off');
});

// One question for the page and for the accept (review RW8F1, L3).
it('names the dependants to an adult who may not manage only when no other adult is in use', function (): void {
    [$karim, $person] = PeopleFixtures::patient('Karim');
    PeopleFixtures::adult($this->group, $person, manages: false);
    $sole = function () use ($karim): array {
        PeopleFixtures::web($karim);

        return PeopleFixtures::page('/app/account/data-rights')[1]['people'][0]['soleManagerOf'];
    };
    expect($sole())->toBe([]);

    DeletionFixtures::off($this->auntPerson, $this->aunt);
    DeletionFixtures::off($this->holderPerson, $this->holder);
    expect($sole())->toBe(['Tuni']);
});

it('names the dependants while the only other manager has an open number move', function (): void {
    PhoneChangeRequest::factory()->support()->create(['user_id' => $this->aunt->id]);
    PeopleFixtures::web($this->holder);

    expect(PeopleFixtures::page('/app/account/data-rights')[1]['people'][0]['soleManagerOf'])->toBe(['Tuni']);
});
