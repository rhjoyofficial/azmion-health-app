<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\AuthPagesContract;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 50 (FR-ACC-08, spec/03 9.2 "Children: guardian consents"): a dependant is asked again too, through
 * a family manager. `ConsentStatus::dueFor` and `isCurrentFor` answer per person; the manager gives the dependant's ticks
 * on `/app/people/{person}/consents/renew` (rows with context `reconsent`, the manager as giver); the gate follows the
 * manager's own consent only; giving tick 1 back takes the deletion request of its withdrawal back (decision 24).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->deletions = ConsentFixtures::deletions();
});

/** A holder with a dependant who has both sign-up consents. @return array{0: User, 1: Person, 2: Person} */
function drcFamily(): array
{
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    FlowsFixtures::consent($holder, $child->id);

    return [$holder->refresh(), $own, $child];
}

/** Version 2 of a sign-up text is published; the accounts are flagged as the publish job does. */
function drcPublish(string $key, User ...$flag): int
{
    test()->clock->advance('1 minute');
    $version = AccountsFlowsFixtures::publishNewVersion($key);
    foreach ($flag as $user) {
        $user->forceFill(['consent_check_due' => true])->save();
    }
    test()->clock->advance('1 minute');

    return $version;
}

/** The headers with a new Idempotency-Key (the consent POSTs of the app are IDEM routes). @param array<string, string> $headers @return array<string, string> */
function drcKeyed(array $headers): array
{
    return $headers + [Idempotency::HEADER => (string) Str::uuid7()];
}

/** How many consent rows these people have. */
function drcRows(Person ...$people): int
{
    return DB::table('consent_records')->whereIn('person_id', array_map(fn (Person $person): string => $person->id, $people))->count();
}

it('answers per person: a dependant is due after a new required version, after a tick-1 withdrawal, and with no consent at all', function (): void {
    [$holder, $own, $child] = drcFamily();
    $status = app(ConsentStatus::class);
    $bare = PeopleFixtures::dependant(FamilyGroup::query()->where('holder_user_id', $holder->id)->sole(), 'Babu', '2022-02-02', 'son');

    expect($status->isCurrentFor($child->id))->toBeTrue()
        ->and($status->dueFor($child->id, 'bn')->all())->toBe([])
        // The thin calls of WP-07 answer for the account's own person.
        ->and($status->isCurrent($holder))->toBe($status->isCurrentFor($own->id))
        ->and($status->due($holder, 'en')->keys()->all())->toBe($status->dueFor($own->id, 'en')->keys()->all())
        // No row at all: both texts are due, the required one first; a person that does not exist is never current.
        ->and($status->isCurrentFor($bare->id))->toBeFalse()
        ->and($status->dueFor($bare->id, 'bn')->keys()->all())->toBe(['signup_required', 'signup_optional'])
        ->and($status->isCurrentFor((string) Str::uuid7()))->toBeFalse();

    // A new optional version is offered again and blocks nobody.
    drcPublish('signup_optional');
    expect($status->isCurrentFor($child->id))->toBeTrue()
        ->and($status->dueFor($child->id, 'bn')->keys()->all())->toBe(['signup_optional']);

    $version = drcPublish('signup_required');
    $due = $status->dueFor($child->id, 'en');
    expect($status->isCurrentFor($child->id))->toBeFalse()
        ->and($due->keys()->all())->toBe(['signup_required', 'signup_optional'])
        ->and([$due['signup_required']->version, $due['signup_required']->locale])->toBe([$version, 'en']);
});

it('reads a withdrawn required tick of a dependant as due, and a text for doctors never', function (): void {
    [$holder, , $child] = drcFamily();
    $status = app(ConsentStatus::class);
    // The seeded text for doctors is version 1 (WP-11): it retires first, and a new version drops no purpose.
    ConsentDocument::query()->where('key', 'doctor_onboarding')->where('status', 'published')->update(['status' => 'retired']);
    ConsentDocument::factory()->published()->create(['key' => 'doctor_onboarding', 'audience' => 'doctor', 'signup_tick' => null, 'purposes' => ['terms', 'recording', 'ai_listening'], 'version' => 3]);
    expect($status->isCurrentFor($child->id))->toBeTrue();

    $this->clock->advance('2 minutes');
    FlowsFixtures::consent($holder, $child->id, 'withdrawn');

    expect($status->isCurrentFor($child->id))->toBeFalse()
        ->and($status->dueFor($child->id, 'bn')->keys()->all())->toBe(['signup_required']);
});

it('shows the manager the page of one dependant with the texts that are due, in the shape the page takes', function (): void {
    [$holder, , $child] = drcFamily();
    $version = drcPublish('signup_required');
    PeopleFixtures::web($holder);   // not flagged: the manager's own consent is another matter

    [$component, $props] = PeopleFixtures::page("/app/people/{$child->id}/consents/renew");

    expect($component)->toBe('patient/account/consent-renew-person')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['person'])->toBe(['personId' => $child->id, 'name' => 'Tuni'])
        ->and(array_map(fn (array $doc): array => [$doc['key'], $doc['version'], $doc['required']], $props['documents']))->toBe([['signup_required', $version, true]])
        ->and($props['documents'][0]['changes'])->toBe([])
        ->and($props['aiListeningOff'])->toBeFalse()
        ->and($props['actions'])->toBe(['submit' => "/app/people/{$child->id}/consents/renew", 'back' => '/app/family']);
});

it('says on the page of a dependant that it is not the viewer\'s own, also when only the optional text is due', function (string $key): void {
    [$holder, , $child] = drcFamily();
    drcPublish($key);
    PeopleFixtures::web($holder);

    [$component, $props] = PeopleFixtures::page("/app/people/{$child->id}/consents/renew");

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and(array_column($props['documents'], 'key'))->toBe([$key])
        ->and($props['own'])->toBeFalse();
})->with(['signup_optional', 'signup_required']);

it('gives a dependant\'s consent again: rows with context reconsent and the manager as giver, and the dependant is current', function (): void {
    [$holder, $own, $child] = drcFamily();
    $version = drcPublish('signup_required');
    PeopleFixtures::web($holder);
    $before = drcRows($child);
    $url = "/app/people/{$child->id}/consents/renew";

    PeopleFixtures::form('post', $url, ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'], $url)
        ->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect('/app/family');

    $row = ConsentFixtures::last($child->id);
    expect(drcRows($child))->toBe($before + 1)
        ->and([$row->key, $row->version, $row->action, $row->purpose, $row->method, $row->context, $row->given_by_user_id])
        ->toBe(['signup_required', $version, 'given', null, 'in_app_tick', 'reconsent', $holder->id])
        ->and(app(ConsentStatus::class)->isCurrentFor($child->id))->toBeTrue()
        // The manager's own consent is not touched by it.
        ->and(app(ConsentStatus::class)->isCurrentFor($own->id))->toBeFalse();
    ActingFor::assertAuditedActingFor($child->id, 'consent.given');
    $this->deletions->shouldNotHaveReceived('cancel');

    // Nothing is due any more: the page has nothing to ask and leads to the person's history.
    PeopleFixtures::visit($url)->assertRedirect("/app/people/{$child->id}/consents");
});

it('takes both ticks of a dependant when both texts are new, and an optional tick left open as a no', function (): void {
    [$holder, , $child] = drcFamily();
    $optional = drcPublish('signup_optional');
    $required = drcPublish('signup_required');
    PeopleFixtures::web($holder);
    $url = "/app/people/{$child->id}/consents/renew";
    [, $props] = PeopleFixtures::page($url);
    expect(array_column($props['documents'], 'key'))->toBe(['signup_required', 'signup_optional']);

    PeopleFixtures::form('post', $url, ['ticks' => ['signup_required' => true, 'signup_optional' => false],
        'versions' => ['signup_required' => $required, 'signup_optional' => $optional], 'shownLocale' => 'bn'], $url)->assertStatus(303)->assertSessionHasNoErrors();

    $status = app(ConsentStatus::class);
    expect([$status->stateOf($child->id, 'signup_required'), $status->stateOf($child->id, 'signup_optional')])->toBe(['given', 'withdrawn'])
        ->and($status->dueFor($child->id, 'bn')->all())->toBe([])
        ->and($status->allows($child->id, 'offers'))->toBeFalse();
});

it('writes nothing without the required tick or with a version the page did not show', function (array $body, string $field): void {
    [$holder, , $child] = drcFamily();
    $version = drcPublish('signup_required');
    PeopleFixtures::web($holder);
    $before = drcRows($child);
    $url = "/app/people/{$child->id}/consents/renew";
    $body = json_decode(str_replace('"V"', (string) $version, (string) json_encode($body)), true);

    $answer = PeopleFixtures::form('post', $url, $body, $url);

    expect($answer->isRedirect())->toBeTrue()
        ->and(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])
        ->and(drcRows($child))->toBe($before)
        ->and(app(ConsentStatus::class)->isCurrentFor($child->id))->toBeFalse();
})->with([
    'the required tick left open' => [['ticks' => ['signup_required' => false], 'versions' => ['signup_required' => 'V'], 'shownLocale' => 'bn'], 'ticks'],
    'an old version' => [['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => 1], 'shownLocale' => 'bn'], 'versions'],
    'no version of the required text' => [['ticks' => ['signup_required' => true], 'versions' => ['signup_optional' => 1], 'shownLocale' => 'bn'], 'versions'],
    'no ticks' => [['versions' => ['signup_required' => 'V'], 'shownLocale' => 'bn'], 'ticks'],
]);

it('lets a manager who ticks only their own through, and the dependant stays due', function (): void {
    [$holder, $own, $child] = drcFamily();
    $version = drcPublish('signup_required', $holder);
    PeopleFixtures::web($holder->refresh());
    PeopleFixtures::visit('/app/account')->assertRedirect('/app/consent/renew');

    // The manager's own page first; after it the dependant who is due is offered, and may be left for later.
    PeopleFixtures::form('post', '/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'], '/app/consent/renew')
        ->assertRedirect("/app/people/{$child->id}/consents/renew");

    $status = app(ConsentStatus::class);
    expect($status->isCurrentFor($own->id))->toBeTrue()
        ->and($holder->refresh()->consent_check_due)->toBeFalse()
        ->and($status->isCurrentFor($child->id))->toBeFalse();
    // A dependant's due consent never locks the adult out of their own care.
    PeopleFixtures::web($holder->refresh());
    PeopleFixtures::visit('/app/account')->assertOk();
    PeopleFixtures::visit('/app/family')->assertOk();
    [, $props] = PeopleFixtures::page("/app/people/{$child->id}/consents/renew");
    expect($props['documents'])->toHaveCount(1);
});

it('shows on the own re-consent page what stays open, the dependants who are due too, and AI listening that stays off (decisions 24 and 50)', function (): void {
    [$holder, $own, $child] = drcFamily();
    PeopleFixtures::web($holder);
    PeopleFixtures::form('put', "/app/people/{$own->id}/ai-listening", ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();
    drcPublish('signup_required', $holder);
    PeopleFixtures::web($holder->refresh());

    $page = json_decode((string) json_encode(PeopleFixtures::visit('/app/consent/renew')->assertOk()->viewData('page')), true);
    $props = array_filter($page['props'], fn (string $key): bool => AuthPagesContract::declares('RenewConsentPageProps', $key), ARRAY_FILTER_USE_KEY);

    expect($page['component'])->toBe('patient/auth/renew-consent')
        ->and(AuthPagesContract::mismatches('RenewConsentPageProps', $props))->toBe([])
        ->and(array_keys($props))->toContain('aiListeningOff', 'links', 'dependantsDue')
        ->and($props['aiListeningOff'])->toBeTrue()
        ->and($props['dataRightsUrl'])->toBe('/app/account/data-rights')
        ->and($props['links'])->toBe(['consentHistory' => "/app/people/{$own->id}/consents", 'devices' => '/app/settings/devices', 'signOut' => '/sign-out'])
        ->and($props['dependantsDue'])->toBe([['personId' => $child->id, 'name' => 'Tuni', 'consentUrl' => "/app/people/{$child->id}/consents/renew"]]);
    // What the page links to opens while the consent waits.
    PeopleFixtures::visit($props['links']['consentHistory'])->assertOk();
    PeopleFixtures::visit($props['links']['devices'])->assertOk();
});

it('leads a manager with no dependant due straight on after their own re-consent', function (): void {
    [$holder, , $child] = drcFamily();
    $version = drcPublish('signup_required', $holder);
    // The dependant was given version 2 already (by the other manager, say).
    FlowsFixtures::consent($holder, $child->id);
    $this->clock->advance('1 minute');
    PeopleFixtures::web($holder->refresh());

    PeopleFixtures::form('post', '/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'], '/app/consent/renew')
        ->assertRedirect('/app');
});

it('takes a dependant\'s tick-1 withdrawal back: the consent is given again and the deletion request of the withdrawal is cancelled', function (): void {
    [$holder, , $child] = drcFamily();
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$child->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    $this->deletions->shouldHaveReceived('open')->once();
    $this->clock->advance('1 minute');
    $status = app(ConsentStatus::class);
    expect($status->isCurrentFor($child->id))->toBeFalse();

    $url = "/app/people/{$child->id}/consents/renew";
    [, $props] = PeopleFixtures::page($url);
    expect(array_column($props['documents'], 'key'))->toBe(['signup_required']);
    PeopleFixtures::form('post', $url, ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => 1], 'shownLocale' => 'bn'], $url)->assertStatus(303)->assertSessionHasNoErrors();

    expect($status->isCurrentFor($child->id))->toBeTrue()
        ->and(ConsentFixtures::last($child->id)->context)->toBe('reconsent');
    $this->deletions->shouldHaveReceived('cancel')->once()->withArgs(fn (User $actor, string $personId): bool => $actor->id === $holder->id && $personId === $child->id);
});

it('says on the page that AI listening stays off when it was withdrawn alone, and keeps it off after the new consent', function (): void {
    [$holder, , $child] = drcFamily();
    PeopleFixtures::web($holder);
    PeopleFixtures::form('put', "/app/people/{$child->id}/ai-listening", ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();
    $version = drcPublish('signup_required');
    $url = "/app/people/{$child->id}/consents/renew";

    [, $props] = PeopleFixtures::page($url);
    expect($props['aiListeningOff'])->toBeTrue();
    PeopleFixtures::form('post', $url, ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'], $url)->assertStatus(303)->assertSessionHasNoErrors();

    expect(app(ConsentStatus::class)->isCurrentFor($child->id))->toBeTrue()
        ->and(app(AiListeningStatus::class)->allowed($child->id))->toBeFalse();
});

it('sends the own person to the own re-consent page, and stays reachable while the manager is not current', function (): void {
    [$holder, $own, $child] = drcFamily();
    $version = drcPublish('signup_required', $holder);
    PeopleFixtures::web($holder->refresh());

    PeopleFixtures::visit("/app/people/{$own->id}/consents/renew")->assertRedirect('/app/consent/renew');
    $ownUrl = "/app/people/{$own->id}/consents/renew";
    PeopleFixtures::form('post', $ownUrl, ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'], $ownUrl)->assertRedirect('/app/consent/renew');
    expect($holder->refresh()->consent_check_due)->toBeTrue();

    // The page of a dependant is open while the manager's own consent waits (ConsentGateRoutesTest lists it).
    PeopleFixtures::visit("/app/people/{$child->id}/consents/renew")->assertOk();
});

it('answers 404 to anyone who does not manage the person, and lets no staff account in (web)', function (): void {
    [, $own, $child] = drcFamily();
    $version = drcPublish('signup_required');
    $before = drcRows($own, $child);
    $url = "/app/people/{$child->id}/consents/renew";
    $body = ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'];

    PeopleFixtures::web(PeopleFixtures::patient('Stranger')[0]);
    PeopleFixtures::visit($url)->assertNotFound();
    PeopleFixtures::form('post', $url, $body, $url)->assertNotFound();
    PeopleFixtures::web(ActingFor::asCaregiver($child, ['bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'act_for']));
    PeopleFixtures::visit($url)->assertNotFound();
    PeopleFixtures::form('post', $url, $body, $url)->assertNotFound();
    AccessFixtures::actor(['OPS']);
    expect(PeopleFixtures::form('post', $url, $body, $url)->getStatusCode())->toBeIn([302, 403, 404]);

    expect(drcRows($own, $child))->toBe($before)->and(app(ConsentStatus::class)->isCurrentFor($child->id))->toBeFalse();
});

it('gives consent again from the app: the own person on /me/consents, a dependant on /profiles/{id}/consents', function (): void {
    [$holder, $own, $child] = drcFamily();
    $headers = PeopleFixtures::app($holder);
    $version = drcPublish('signup_required', $holder);
    $body = ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'];
    PeopleFixtures::api('GET', '/api/v1/me', [], $headers)->assertForbidden()->assertJsonPath('code', 'consent_required');

    $answer = PeopleFixtures::api('POST', '/api/v1/me/consents', $body, drcKeyed($headers))->assertCreated();
    expect($answer->json('data'))->toHaveCount(1)
        ->and($answer->json('data.0'))->toMatchArray(['document_key' => 'signup_required', 'version' => $version, 'action' => 'given', 'context' => 'reconsent',
            'given_by' => ['kind' => 'self', 'name' => 'Rahima Begum']])
        ->and($answer->json('data.0.id'))->toBe(ConsentFixtures::last($own->id)->id)
        ->and($holder->refresh()->consent_check_due)->toBeFalse();
    PeopleFixtures::api('GET', '/api/v1/me', [], $headers)->assertOk();

    $this->clock->advance('1 minute');
    $forChild = PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents", $body, drcKeyed($headers))->assertCreated();
    $row = ConsentFixtures::last($child->id);
    expect($forChild->json('data.0'))->toMatchArray(['id' => $row->id, 'context' => 'reconsent', 'given_by' => ['kind' => 'guardian', 'name' => 'Rahima Begum']])
        ->and([$row->version, $row->given_by_user_id])->toBe([$version, $holder->id])
        ->and(app(ConsentStatus::class)->isCurrentFor($child->id))->toBeTrue();
});

it('answers the first answer again for the same Idempotency-Key, and writes once', function (): void {
    [$holder, , $child] = drcFamily();
    $version = drcPublish('signup_required');
    $headers = drcKeyed(PeopleFixtures::app($holder));
    $body = ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'];
    $before = drcRows($child);

    $first = PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents", $body, $headers)->assertCreated();
    $this->clock->advance('1 minute');
    $again = PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents", $body, $headers)->assertCreated();

    expect($again->json('data.0.id'))->toBe($first->json('data.0.id'))
        ->and($again->headers->get(Idempotency::REPLAYED_HEADER))->toBe('true')
        ->and(drcRows($child))->toBe($before + 1);

    // An IDEM route takes no call without its key.
    PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents", $body, PeopleFixtures::app($holder))->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
    PeopleFixtures::api('POST', '/api/v1/me/consents', $body, PeopleFixtures::app($holder))->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
});

it('refuses the app the same way: fields, strangers, a caregiver, a doctor app', function (): void {
    [$holder, $own, $child] = drcFamily();
    $version = drcPublish('signup_required');
    $headers = PeopleFixtures::app($holder);
    $body = ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'];
    $before = drcRows($own, $child);
    $url = "/api/v1/profiles/{$child->id}/consents";

    PeopleFixtures::api('POST', $url, ['ticks' => ['signup_required' => false], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'], drcKeyed($headers))
        ->assertStatus(422)->assertJsonPath('code', 'consent_tick_required');
    PeopleFixtures::api('POST', $url, ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => 1], 'shownLocale' => 'bn'], drcKeyed($headers))
        ->assertStatus(409)->assertJsonPath('code', 'consent_text_changed');
    PeopleFixtures::api('POST', $url, ['ticks' => 'yes'], drcKeyed($headers))->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    // The own person declines on /me/consents: nothing is written (the app signs out by itself, as WP-07's gate says).
    PeopleFixtures::api('POST', '/api/v1/me/consents', ['ticks' => ['signup_required' => false], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'], drcKeyed($headers))
        ->assertStatus(422)->assertJsonPath('code', 'consent_required');

    $stranger = PeopleFixtures::app(PeopleFixtures::patient('Stranger')[0]);
    PeopleFixtures::api('POST', $url, $body, drcKeyed($stranger))->assertNotFound();
    $caregiver = PeopleFixtures::app(ActingFor::asCaregiver($child, ['consults', 'consult_on_behalf', 'act_for']));
    PeopleFixtures::api('POST', $url, $body, drcKeyed($caregiver))->assertNotFound();
    PeopleFixtures::api('POST', '/api/v1/me/consents', $body, drcKeyed(ConsentFixtures::doctorApp()))->assertForbidden();
    PeopleFixtures::api('POST', '/api/v1/profiles/'.Str::uuid7().'/consents', $body, drcKeyed($headers))->assertNotFound();

    expect(drcRows($own, $child))->toBe($before);
});

it('tells a guest at the sign-in gate only that AI listening stays off: no link and no name of a dependant (decision 24)', function (): void {
    [$holder, $own, $child] = drcFamily();
    ConsentFixtures::actor($holder);
    app(SetAiListening::class)->handle($holder, $own->id, false);
    drcPublish('signup_required');
    // The dependant is due as well, and the gate does not say so.
    expect(app(ConsentStatus::class)->isCurrentFor($child->id))->toBeFalse();
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    FlowsFixtures::webSignIn($holder->refresh(), 'app')->assertRedirect('/app/sign-in/gates/consent');

    $answer = $this->get('/app/sign-in/gates/consent')->assertOk();
    $page = json_decode((string) json_encode($answer->viewData('page')), true);
    $props = array_filter($page['props'], fn (string $key): bool => AuthPagesContract::declares('RenewConsentPageProps', $key), ARRAY_FILTER_USE_KEY);

    $this->assertGuest();
    expect(AuthPagesContract::mismatches('RenewConsentPageProps', $props))->toBe([])
        ->and($page['props']['aiListeningOff'] ?? null)->toBeTrue()
        ->and(array_key_exists('links', $page['props']))->toBeTrue()
        ->and($page['props']['links'])->toBeNull()
        ->and($page['props']['dependantsDue'] ?? null)->toBe([])
        ->and($page['props']['dataRightsUrl'])->toBe('/app/account/data-rights')
        ->and((string) $answer->getContent())->not->toContain('Tuni')->not->toContain($child->id)->not->toContain($own->id);
});

it('says at the gate that AI listening is not off for a person who never turned it off', function (): void {
    [$holder] = PeopleFixtures::patient();
    drcPublish('signup_required');
    FlowsFixtures::webSignIn($holder->refresh(), 'app')->assertRedirect('/app/sign-in/gates/consent');

    $props = json_decode((string) json_encode($this->get('/app/sign-in/gates/consent')->assertOk()->viewData('page')), true)['props'];

    expect($props['aiListeningOff'] ?? null)->toBeFalse();
});
