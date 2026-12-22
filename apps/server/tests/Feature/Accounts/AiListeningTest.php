<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Events\AiListeningChanged;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ActingFor;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 24, CR-07, FR-ACC-18 (PA-96, `PUT /profiles/{id}/ai-listening`): AI listening is withdrawn ALONE
 * and the service is kept. One row on the current `signup_required` text with the purpose `ai_listening`; no step-up in
 * either direction; the public event AiListeningChanged after commit; `AiListeningStatus::allowed` is the one read: the
 * whole required text is given AND the purpose is not withdrawn. The choice stands across new versions of the text.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Event::fake([AiListeningChanged::class]);
});

/** A holder with a dependant who has both sign-up consents. @return array{0: User, 1: Person, 2: Person} */
function ailFamily(): array
{
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    FlowsFixtures::consent($holder, $child->id);

    return [$holder->refresh(), $own, $child];
}

/** How many consent rows these people have. */
function ailRows(Person ...$people): int
{
    return DB::table('consent_records')->whereIn('person_id', array_map(fn (Person $person): string => $person->id, $people))->count();
}

function ailAllowed(Person $person): bool
{
    return app(AiListeningStatus::class)->allowed($person->id);
}

it('turns AI listening off alone, with no step-up: one row on the required text, the service kept, the event after it', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $before = ailRows($person);
    expect(ailAllowed($person))->toBeTrue();
    $this->clock->set('2027-01-15 06:05:00.250000');

    PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();

    $row = ConsentFixtures::last($person->id);
    expect(ailRows($person))->toBe($before + 1)
        ->and([$row->key, $row->version, $row->purpose, $row->action, $row->method, $row->context, $row->given_by_user_id])
        ->toBe(['signup_required', 1, 'ai_listening', 'withdrawn', 'in_app_tick', 'settings', $user->id])
        ->and(ailAllowed($person))->toBeFalse()
        // The service is kept: the whole text is still given, nothing is due, no flag, recording still allowed.
        ->and(app(ConsentStatus::class)->stateOf($person->id, 'signup_required'))->toBe('given')
        ->and(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeTrue()
        ->and($user->consent_check_due)->toBeFalse()
        ->and(app(ConsentStatus::class)->allows($person->id, 'recording'))->toBeTrue()
        ->and(app(ConsentStatus::class)->allows($person->id, 'ai_listening'))->toBeFalse();

    $audit = AccessFixtures::audits('consent.withdrawn');
    expect($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->after, true))->toMatchArray(['key' => 'signup_required', 'purpose' => 'ai_listening']);
    Event::assertDispatchedTimes(AiListeningChanged::class, 1);
    Event::assertDispatched(AiListeningChanged::class, fn (AiListeningChanged $event): bool => $event->personId === $person->id
        && $event->allowed === false && $event->at->format('Y-m-d H:i:s.u') === '2027-01-15 06:05:00.250000');
});

it('gives AI listening back the same way, and writes nothing when nothing changes', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $url = "/app/people/{$person->id}/ai-listening";
    $before = ailRows($person);

    // On already: no row, no event.
    PeopleFixtures::form('put', $url, ['enabled' => true])->assertStatus(303)->assertSessionHasNoErrors();
    expect(ailRows($person))->toBe($before);
    Event::assertNotDispatched(AiListeningChanged::class);

    $this->clock->advance('1 minute');
    PeopleFixtures::form('put', $url, ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();
    $this->clock->advance('1 minute');
    PeopleFixtures::form('put', $url, ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();
    expect(ailRows($person))->toBe($before + 1)->and(ailAllowed($person))->toBeFalse();

    $this->clock->advance('1 minute');
    PeopleFixtures::form('put', $url, ['enabled' => true])->assertStatus(303)->assertSessionHasNoErrors();
    $row = ConsentFixtures::last($person->id);
    expect(ailRows($person))->toBe($before + 2)
        ->and([$row->key, $row->purpose, $row->action])->toBe(['signup_required', 'ai_listening', 'given'])
        ->and(ailAllowed($person))->toBeTrue();
    Event::assertDispatchedTimes(AiListeningChanged::class, 2);
    Event::assertDispatched(AiListeningChanged::class, fn (AiListeningChanged $event): bool => $event->personId === $person->id && $event->allowed === true);
});

it('reads as allowed only when the whole required text is given and the purpose is not withdrawn', function (): void {
    // Never consented at all.
    $bare = FlowsFixtures::patient(consent: false);
    $barePerson = Person::query()->where('user_id', $bare->id)->sole();
    expect(ailAllowed($barePerson))->toBeFalse();

    // The purpose given back once, then all of tick 1 withdrawn: not allowed.
    [$user, $person] = PeopleFixtures::patient();
    ConsentFixtures::actor($user);
    $set = app(SetAiListening::class);
    $set->handle($user, $person->id, false);
    $this->clock->advance('1 minute');
    $set->handle($user, $person->id, true);
    expect(ailAllowed($person))->toBeTrue();
    $this->clock->advance('1 minute');
    // The fixture writes its rows one minute before now: at the time of the row above, and whole-text rows of their own.
    FlowsFixtures::consent($user, $person->id, 'withdrawn');
    expect(app(ConsentStatus::class)->stateOf($person->id, 'signup_required'))->toBe('withdrawn')
        ->and(ailAllowed($person))->toBeFalse();
});

it('keeps the choice across a new version of the text: off stays off after the person accepts version 2', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => false])->assertStatus(303);
    $this->clock->advance('1 minute');

    $version = AccountsFlowsFixtures::publishNewVersion('signup_required');
    $user->forceFill(['consent_check_due' => true])->save();
    $this->clock->advance('1 minute');
    PeopleFixtures::web($user->refresh());
    PeopleFixtures::form('post', '/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version]], '/app/consent/renew')->assertRedirect();

    expect(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeTrue()
        ->and(ailAllowed($person))->toBeFalse();

    // Giving it back is a row on the text that is current now.
    $this->clock->advance('1 minute');
    PeopleFixtures::web($user->refresh());
    PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => true])->assertStatus(303)->assertSessionHasNoErrors();
    $row = ConsentFixtures::last($person->id);
    expect([$row->key, $row->version, $row->purpose, $row->action])->toBe(['signup_required', $version, 'ai_listening', 'given'])
        ->and(ailAllowed($person))->toBeTrue();
});

it('does not give AI listening back for a person whose required text is not given: nothing is written', function (): void {
    [$holder, , $child] = ailFamily();
    FlowsFixtures::consent($holder, $child->id, 'withdrawn');
    $this->clock->advance('1 minute');
    PeopleFixtures::web($holder);
    $before = ailRows($child);

    $answer = PeopleFixtures::form('put', "/app/people/{$child->id}/ai-listening", ['enabled' => true])->assertStatus(303);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['enabled'])
        ->and(ailRows($child))->toBe($before)
        ->and(ailAllowed($child))->toBeFalse()
        ->and(AccessFixtures::problem(fn () => app(SetAiListening::class)->handle($holder, $child->id, true)))->toBe('consent_required_for_person');
    Event::assertNotDispatched(AiListeningChanged::class);
});

it('lets a family manager switch it for a dependant, and the audit row says for whom', function (): void {
    [$holder, $own, $child] = ailFamily();
    PeopleFixtures::web($holder);

    PeopleFixtures::form('put', "/app/people/{$child->id}/ai-listening", ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();

    $row = ConsentFixtures::last($child->id);
    expect([$row->purpose, $row->action, $row->given_by_user_id])->toBe(['ai_listening', 'withdrawn', $holder->id])
        ->and(ailAllowed($child))->toBeFalse()
        // The manager's own listening is another person's choice.
        ->and(ailAllowed($own))->toBeTrue();
    ActingFor::assertAuditedActingFor($child->id, 'consent.withdrawn');
    Event::assertDispatched(AiListeningChanged::class, fn (AiListeningChanged $event): bool => $event->personId === $child->id && $event->allowed === false);
});

it('tells the listeners only after the commit: a change that is rolled back sends no event', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    ConsentFixtures::actor($user);

    try {
        DB::transaction(function () use ($user, $person): void {
            app(SetAiListening::class)->handle($user, $person->id, false);
            Event::assertNotDispatched(AiListeningChanged::class);

            throw new RuntimeException('the outer work failed');
        });
    } catch (RuntimeException) {
        // The row is gone with the transaction.
    }

    expect(ailAllowed($person))->toBeTrue();
    Event::assertNotDispatched(AiListeningChanged::class);
});

it('asks for a yes or a no on its field', function (mixed $value): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $before = ailRows($person);

    $answer = PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", $value === null ? [] : ['enabled' => $value])->assertStatus(303);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['enabled'])
        ->and(ailRows($person))->toBe($before);
})->with(['nothing' => [null], 'a word' => ['maybe'], 'a list' => [['a']]]);

it('answers 404 to a stranger and to a caregiver with every scope, and never lets a staff account in (web)', function (): void {
    [, $own, $child] = ailFamily();
    $before = ailRows($own, $child);

    PeopleFixtures::web(PeopleFixtures::patient('Stranger')[0], stepUp: true);
    PeopleFixtures::form('put', "/app/people/{$own->id}/ai-listening", ['enabled' => false])->assertNotFound();
    PeopleFixtures::form('put', "/app/people/{$child->id}/ai-listening", ['enabled' => false])->assertNotFound();
    // spec/03 M02: a caregiver never switches AI listening, whatever the link allows.
    PeopleFixtures::web(ActingFor::asCaregiver($own, ['bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'act_for']), stepUp: true);
    PeopleFixtures::form('put', "/app/people/{$own->id}/ai-listening", ['enabled' => false])->assertNotFound();
    AccessFixtures::actor(['OPS']);
    expect(PeopleFixtures::form('put', "/app/people/{$own->id}/ai-listening", ['enabled' => false])->getStatusCode())->toBeIn([302, 403, 404]);

    expect(ailRows($own, $child))->toBe($before)->and(ailAllowed($own))->toBeTrue();
    Event::assertNotDispatched(AiListeningChanged::class);
});

it('switches it from the app for the own person and a dependant, and answers what is true now', function (): void {
    [$holder, $own, $child] = ailFamily();
    $headers = PeopleFixtures::app($holder);

    PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => false], $headers)->assertOk()->assertExactJson(['enabled' => false]);
    $this->clock->advance('1 minute');
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$child->id}/ai-listening", ['enabled' => false], $headers)->assertOk()->assertExactJson(['enabled' => false]);
    $this->clock->advance('1 minute');
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => true], $headers)->assertOk()->assertExactJson(['enabled' => true]);

    expect(ailAllowed($own))->toBeTrue()->and(ailAllowed($child))->toBeFalse();
    Event::assertDispatchedTimes(AiListeningChanged::class, 3);

    PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => 'maybe'], $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['enabled']]);
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$child->id}/ai-listening", ['enabled' => true], $headers)->assertOk();
    // Turning it off is never refused, also for a person whose required text is withdrawn; turning it on is.
    $this->clock->advance('2 minutes');
    FlowsFixtures::consent($holder, $child->id, 'withdrawn');
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$child->id}/ai-listening", ['enabled' => false], $headers)->assertOk()->assertExactJson(['enabled' => false]);
    $this->clock->advance('1 minute');
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$child->id}/ai-listening", ['enabled' => true], $headers)->assertStatus(409)->assertJsonPath('code', 'consent_required_for_person');
});

it('answers 404 on the API to a stranger and a caregiver, and refuses a doctor app', function (): void {
    [, $own, $child] = ailFamily();
    $before = ailRows($own, $child);

    $stranger = PeopleFixtures::app(PeopleFixtures::patient('Stranger')[0], stepUp: true);
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => false], $stranger)->assertNotFound();
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$child->id}/ai-listening", ['enabled' => false], $stranger)->assertNotFound();
    $caregiver = PeopleFixtures::app(ActingFor::asCaregiver($own, ['consults', 'consult_on_behalf', 'act_for']), stepUp: true);
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => false], $caregiver)->assertNotFound();
    PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => false], ConsentFixtures::doctorApp())->assertForbidden();

    expect(ailRows($own, $child))->toBe($before);
    Event::assertNotDispatched(AiListeningChanged::class);
});

it('stays reachable while the required consent is not current, on the website and in the app', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    AccountsFlowsFixtures::publishNewVersion('signup_required');
    $user->forceFill(['consent_check_due' => true])->save();
    $this->clock->advance('1 minute');

    PeopleFixtures::web($user->refresh());
    PeopleFixtures::visit('/app/account')->assertRedirect('/app/consent/renew');
    PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();
    // The person accepted version 1 only: the row goes on the text they accepted the purpose under, the current one.
    expect(ConsentFixtures::last($person->id)->purpose)->toBe('ai_listening')->and(ailAllowed($person))->toBeFalse();
});

// Beside the first case of this file, whose audit line is wrong: the audit keeps `key` and `purpose` hashed (only listed
// field names are clear, AuditFieldClassifier), so that line can never read them.
it('turns AI listening off alone: the audit row holds version and action, the event comes after the row', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $this->clock->set('2027-01-15 06:05:00.250000');

    PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();

    $audit = AccessFixtures::audits('consent.withdrawn');
    $after = json_decode((string) $audit[0]->after, true);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->actor_user_id)->toBe($user->id)
        ->and($after)->toMatchArray(['version' => 1, 'action' => 'withdrawn'])
        ->and($after)->toHaveKeys(['key', 'purpose', 'context'])
        ->and(ailAllowed($person))->toBeFalse();
    Event::assertDispatchedTimes(AiListeningChanged::class, 1);
    Event::assertDispatched(AiListeningChanged::class, fn (AiListeningChanged $event): bool => $event->personId === $person->id
        && $event->allowed === false && $event->at->format('Y-m-d H:i:s.u') === '2027-01-15 06:05:00.250000');
});
