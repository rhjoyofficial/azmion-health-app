<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Review of WP-08 group C, L2 and L3 (plan-WP-08 decisions 24, 25 and 50).
 * L2: the optional sign-up tick can be given back on the website after it was withdrawn: the consent page leads to its
 * text (`actions.agreeOptional`), and only a tick on that text, in the version and the language shown, is a yes.
 * L3: while no required sign-up text is published nobody reads as current, also when the optional one is.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->deletions = ConsentFixtures::deletions();
});

/** A holder with a dependant; both optional ticks are withdrawn when $withdrawn. @return array{0: User, 1: Person, 2: Person} */
function opcFamily(bool $withdrawn = true): array
{
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    FlowsFixtures::consent($holder, $child->id);
    PeopleFixtures::web($holder->refresh());
    foreach ($withdrawn ? [$own, $child] : [] as $person) {
        PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_optional/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    }
    test()->clock->advance('1 minute');

    return [$holder, $own, $child];
}

function opcUrl(Person $person): string
{
    return "/app/people/{$person->id}/consents/optional";
}

/** @return array<string, mixed> */
function opcBody(array $change = []): array
{
    return [...['ticks' => ['signup_optional' => true], 'versions' => ['signup_optional' => 1], 'shownLocale' => 'bn'], ...$change];
}

function opcLink(Person $person): ?string
{
    $actions = PeopleFixtures::page("/app/people/{$person->id}/consents")[1]['actions'];
    expect($actions)->toHaveKey('agreeOptional');

    return $actions['agreeOptional'];
}

function opcRows(Person ...$people): int
{
    return DB::table('consent_records')->whereIn('person_id', array_map(fn (Person $person): string => $person->id, $people))->count();
}

it('leads from the consent page to the optional text while it is not given, for the own person and a dependant', function (): void {
    [$holder, $own, $child] = opcFamily(withdrawn: false);
    expect([opcLink($own), opcLink($child)])->toBe([null, null]);

    foreach ([$own, $child] as $person) {
        PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_optional/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    }
    expect([opcLink($own), opcLink($child)])->toBe([opcUrl($own), opcUrl($child)]);

    // While the required consent waits, that one is asked first.
    $this->clock->advance('1 minute');
    AccountsFlowsFixtures::publishNewVersion();
    expect([opcLink($own), opcLink($child)])->toBe([null, null]);
});

it('shows the optional text alone, on the page of a person\'s consent, in the shape that page takes', function (): void {
    [, , $child] = opcFamily();

    [$component, $props] = PeopleFixtures::page(opcUrl($child));

    expect($component)->toBe('patient/account/consent-renew-person')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['person'])->toBe(['personId' => $child->id, 'name' => 'Tuni'])
        ->and(array_map(fn (array $doc): array => [$doc['key'], $doc['version'], $doc['locale'], $doc['required']], $props['documents']))->toBe([['signup_optional', 1, 'bn', false]])
        ->and($props['aiListeningOff'])->toBeFalse()
        ->and($props['actions'])->toBe(['submit' => opcUrl($child), 'back' => "/app/people/{$child->id}/consents"]);
});

it('says whose optional consent the page is about: the viewer\'s own, or a dependant\'s', function (): void {
    [, $own, $child] = opcFamily();

    foreach ([[$own, true], [$child, false]] as [$person, $isOwn]) {
        [$component, $props] = PeopleFixtures::page(opcUrl($person));

        expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
            ->and($props['own'])->toBe($isOwn);
    }
});

it('gives the optional consent back: one row on the text that was shown, and the purposes count again', function (string $who): void {
    [$holder, $own, $child] = opcFamily();
    $person = $who === 'the own person' ? $own : $child;
    $before = opcRows($own, $child);
    expect(app(ConsentStatus::class)->allows($person->id, 'offers'))->toBeFalse();

    PeopleFixtures::form('post', opcUrl($person), opcBody(['shownLocale' => 'en']), opcUrl($person))
        ->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect("/app/people/{$person->id}/consents");

    $row = ConsentFixtures::last($person->id);
    expect(opcRows($own, $child))->toBe($before + 1)
        ->and([$row->key, $row->version, $row->locale, $row->purpose, $row->action, $row->method, $row->context, $row->given_by_user_id])
        ->toBe(['signup_optional', 1, 'en', null, 'given', 'in_app_tick', 'settings', $holder->id])
        ->and(app(ConsentStatus::class)->allows($person->id, 'offers'))->toBeTrue()
        ->and(opcLink($person))->toBeNull();
    $this->deletions->shouldNotHaveReceived('cancel');
    if ($who === 'a dependant') {
        ActingFor::assertAuditedActingFor($child->id, 'consent.given');
    }

    // A second tap: given already, no second row, and the page has nothing to ask.
    $this->clock->advance('1 minute');
    PeopleFixtures::form('post', opcUrl($person), opcBody(), opcUrl($person))->assertStatus(303)->assertSessionHasNoErrors();
    expect(opcRows($own, $child))->toBe($before + 1);
    PeopleFixtures::visit(opcUrl($person))->assertRedirect("/app/people/{$person->id}/consents");
})->with(['the own person', 'a dependant']);

it('writes nothing without the tick, the version or the language of the text that was shown', function (array $change, string $field): void {
    [, $own] = opcFamily();
    $before = opcRows($own);

    $answer = PeopleFixtures::form('post', opcUrl($own), opcBody($change), opcUrl($own))->assertRedirect();

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])
        ->and(opcRows($own))->toBe($before);
})->with([
    'the tick left open' => [['ticks' => ['signup_optional' => false]], 'ticks'],
    'a tick on the other text' => [['ticks' => ['signup_required' => true]], 'ticks'],
    'an old version' => [['versions' => ['signup_optional' => 7]], 'versions'],
    'the version of the other text' => [['versions' => ['signup_required' => 1]], 'versions'],
    'no language' => [['shownLocale' => null], 'shownLocale'],
]);

it('takes no optional yes while the required consent of the person is not current', function (): void {
    [$holder, $own, $child] = opcFamily();
    $this->clock->advance('1 minute');
    AccountsFlowsFixtures::publishNewVersion();
    $before = opcRows($own, $child);

    // The gate has not reached the manager yet; the dependant's own required text waits.
    PeopleFixtures::visit(opcUrl($child))->assertRedirect("/app/people/{$child->id}/consents");
    $answer = PeopleFixtures::form('post', opcUrl($child), opcBody(), opcUrl($child))->assertStatus(303);
    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['ticks']);

    // And behind the gate the page is closed like every other (the list of decision 24 does not name it).
    $holder->forceFill(['consent_check_due' => true])->save();
    PeopleFixtures::web($holder->refresh());
    PeopleFixtures::visit(opcUrl($own))->assertRedirect('/app/consent/renew');
    PeopleFixtures::form('post', opcUrl($own), opcBody(), opcUrl($own))->assertRedirect('/app/consent/renew');
    expect(opcRows($own, $child))->toBe($before);
});

it('answers 404 to anyone who does not manage the person, and lets no staff account and no guest in', function (): void {
    [, $own, $child] = opcFamily();
    $before = opcRows($own, $child);
    $callers = [PeopleFixtures::patient('Stranger')[0], ActingFor::asCaregiver($own, ['bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'act_for'])];

    foreach ($callers as $caller) {
        PeopleFixtures::web($caller);
        foreach ([$own, $child] as $person) {
            PeopleFixtures::visit(opcUrl($person))->assertNotFound();
            PeopleFixtures::form('post', opcUrl($person), opcBody(), opcUrl($person))->assertNotFound();
        }
        PeopleFixtures::form('post', '/app/people/'.Str::uuid7().'/consents/optional', opcBody())->assertNotFound();
    }
    AccessFixtures::actor(['OPS']);
    expect(PeopleFixtures::visit(opcUrl($own))->getStatusCode())->toBeIn([302, 403, 404])
        ->and(PeopleFixtures::form('post', opcUrl($own), opcBody(), opcUrl($own))->getStatusCode())->toBeIn([302, 303, 403, 404]);
    app('auth')->forgetGuards();
    expect(PeopleFixtures::form('post', opcUrl($own), opcBody(), opcUrl($own))->getStatusCode())->toBeIn([302, 303, 401]);

    expect(opcRows($own, $child))->toBe($before);
});

it('reads nobody as current while no required text is published, also when the optional one is', function (): void {
    [$holder, $own, $child] = opcFamily(withdrawn: false);
    $status = app(ConsentStatus::class);
    expect([$status->isCurrent($holder), $status->isCurrentFor($own->id), $status->isCurrentFor($child->id)])->toBe([true, true, true]);

    DB::table('consent_documents')->where('key', 'signup_required')->update(['status' => 'retired']);

    expect([$status->isCurrent($holder), $status->isCurrentFor($own->id), $status->isCurrentFor($child->id)])->toBe([false, false, false])
        ->and($status->dueFor($child->id, 'bn')->has('signup_required'))->toBeTrue()
        ->and($status->dueAmong([$own->id, $child->id]))->toBe([$own->id, $child->id])
        ->and(app(AiListeningStatus::class)->allowed($own->id))->toBeFalse();
});

it('takes no answer while no required text is published: the optional one alone never opens the gate', function (): void {
    [$holder, $own, $child] = opcFamily(withdrawn: false);
    DB::table('consent_documents')->where('key', 'signup_required')->update(['status' => 'retired']);
    $holder->forceFill(['consent_check_due' => true])->save();
    PeopleFixtures::web($holder->refresh());
    $before = opcRows($own, $child);
    $body = ['ticks' => ['signup_required' => true, 'signup_optional' => true], 'versions' => ['signup_required' => 1, 'signup_optional' => 1], 'shownLocale' => 'bn'];

    $this->postJson('/app/consent/renew', $body)->assertStatus(422)->assertJsonPath('code', 'consent_required');
    $answer = PeopleFixtures::form('post', "/app/people/{$child->id}/consents/renew", $body)->assertStatus(303);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['versions'])
        ->and(opcRows($own, $child))->toBe($before)
        ->and($holder->refresh()->consent_check_due)->toBeTrue();
});
