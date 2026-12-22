<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\Consent\RenewConsent;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Events\AiListeningChanged;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Review of WP-08 group C, M1 and M2 (plan-WP-08 decision 24, CR-07, FR-ACC-18, FL-60 step 3).
 * M1: AI listening is on only while the required consent is CURRENT, and it cannot be turned on before: a yes would name
 * a version the person was never shown. Turning it off is always open. The person's own choice stays stored and counts
 * again once the new text is accepted.
 * M2: whatever changes the answer tells the listeners, not the single switch alone: withdrawing everything, and giving
 * it back. Once, after the commit, and not when the answer stays the same.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->deletions = ConsentFixtures::deletions();
    Event::fake([AiListeningChanged::class]);
});

/** A holder with a dependant who has both sign-up consents. @return array{0: User, 1: Person, 2: Person} */
function alaFamily(): array
{
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    FlowsFixtures::consent($holder, $child->id);

    return [$holder->refresh(), $own, $child];
}

/** A new required text: nobody's consent is current any more. */
function alaPublish(): int
{
    test()->clock->advance('1 minute');
    $version = AccountsFlowsFixtures::publishNewVersion();
    test()->clock->advance('1 minute');

    return $version;
}

function alaAllowed(Person $person): bool
{
    return app(AiListeningStatus::class)->allowed($person->id);
}

function alaSwitch(Person $person, bool $on): void
{
    PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => $on])->assertStatus(303);
}

/** Accepts the required text again: the own person on their own page, a dependant on theirs. */
function alaAccept(User $holder, Person $person, int $version): void
{
    PeopleFixtures::web($holder->refresh(), stepUp: true);
    $url = $person->user_id === $holder->id ? '/app/consent/renew' : "/app/people/{$person->id}/consents/renew";
    PeopleFixtures::form('post', $url, ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'], $url)
        ->assertStatus(303)->assertSessionHasNoErrors();
}

/** @return list<bool> what the listeners were told about this person, in order */
function alaTold(Person $person): array
{
    return Event::dispatched(AiListeningChanged::class, fn (AiListeningChanged $event): bool => $event->personId === $person->id)
        ->map(fn (array $arguments): bool => $arguments[0]->allowed)->values()->all();
}

it('is not allowed while the required consent is not current, for the own person and a dependant', function (): void {
    [$holder, $own, $child] = alaFamily();
    expect([alaAllowed($own), alaAllowed($child)])->toBe([true, true]);

    alaPublish();

    expect([alaAllowed($own), alaAllowed($child)])->toBe([false, false]);
    PeopleFixtures::web($holder);
    foreach ([$own, $child] as $person) {
        [, $props] = PeopleFixtures::page("/app/people/{$person->id}/consents");
        expect($props['aiListening'])->toBeFalse();
    }
});

it('refuses to turn it on while the required consent is not current: no yes on a version nobody was shown', function (): void {
    [$holder, $own, $child] = alaFamily();
    PeopleFixtures::web($holder);
    alaSwitch($own, false);
    alaSwitch($child, false);
    alaPublish();
    $holder->forceFill(['consent_check_due' => true])->save();
    $before = DB::table('consent_records')->count();
    PeopleFixtures::web($holder->refresh());

    foreach ([$own, $child] as $person) {
        $answer = PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => true])->assertStatus(303);
        expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['enabled']);
        PeopleFixtures::api('PUT', "/api/v1/profiles/{$person->id}/ai-listening", ['enabled' => true], PeopleFixtures::app($holder))
            ->assertStatus(409)->assertJsonPath('code', 'consent_required_for_person');
    }

    expect(DB::table('consent_records')->count())->toBe($before)
        ->and([alaAllowed($own), alaAllowed($child)])->toBe([false, false])
        ->and([alaTold($own), alaTold($child)])->toBe([[false], [false]]);
});

it('refuses it as well when it was never turned off: on is not true while the text waits', function (): void {
    [$holder, $own] = alaFamily();
    alaPublish();

    PeopleFixtures::api('PUT', "/api/v1/profiles/{$own->id}/ai-listening", ['enabled' => true], PeopleFixtures::app($holder))
        ->assertStatus(409)->assertJsonPath('code', 'consent_required_for_person');
});

it('is always open to turn off, and tells a consult that runs, also while the new text waits', function (): void {
    [$holder, $own] = alaFamily();
    alaPublish();
    PeopleFixtures::web($holder);

    alaSwitch($own, false);

    $row = ConsentFixtures::last($own->id);
    expect([$row->purpose, $row->action])->toBe(['ai_listening', 'withdrawn'])
        ->and(alaTold($own))->toBe([false]);
});

it('counts the stored choice again after the renewal: a yes is a yes, a no stays a no', function (): void {
    [$holder, $own, $child] = alaFamily();
    PeopleFixtures::web($holder);
    alaSwitch($child, false);
    $version = alaPublish();
    expect([alaAllowed($own), alaAllowed($child)])->toBe([false, false]);

    alaAccept($holder, $own, $version);
    alaAccept($holder, $child, $version);

    expect(app(ConsentStatus::class)->isCurrentFor($child->id))->toBeTrue()
        ->and([alaAllowed($own), alaAllowed($child)])->toBe([true, false])
        // The answer of the own person went from no to yes; the one of the child is the no it was.
        ->and([alaTold($own), alaTold($child)])->toBe([[true], [false]]);
});

it('tells the listeners when the whole required tick is withdrawn, once, and once more when it is given back', function (string $who): void {
    [$holder, $own, $child] = alaFamily();
    $person = $who === 'the own person' ? $own : $child;
    PeopleFixtures::web($holder, stepUp: true);

    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    expect(alaAllowed($person))->toBeFalse()->and(alaTold($person))->toBe([false]);

    $this->clock->advance('1 minute');
    alaAccept($holder, $person, 1);
    expect(alaAllowed($person))->toBeTrue()->and(alaTold($person))->toBe([false, true]);
})->with(['the own person', 'a dependant']);

it('tells the listeners the same way from the app', function (): void {
    [$holder, $own, $child] = alaFamily();
    $headers = PeopleFixtures::app($holder, stepUp: true);
    foreach ([[$child, "/api/v1/profiles/{$child->id}"], [$own, '/api/v1/me']] as [$person, $base]) {
        $row = (string) DB::table('consent_current')->where('person_id', $person->id)->where('key', 'signup_required')->whereNull('purpose')->value('consent_record_id');
        PeopleFixtures::api('POST', "{$base}/consents/{$row}/withdraw", [], $headers)->assertOk();
        $this->clock->advance('1 minute');
        PeopleFixtures::api('POST', "{$base}/consents", ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => 1], 'shownLocale' => 'en'],
            [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated();

        expect(alaTold($person))->toBe([false, true]);
    }
});

it('stops a consult that runs when everything is withdrawn while a new text waits', function (): void {
    // The consult began before the new text: the publish told nobody and it runs on. This withdrawal must reach it, though
    // the answer for a NEW consult was no already.
    [$holder, $own] = alaFamily();
    alaPublish();
    expect(alaTold($own))->toBe([]);
    PeopleFixtures::web($holder->refresh(), stepUp: true);

    PeopleFixtures::form('post', "/app/people/{$own->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();

    expect(alaTold($own))->toBe([false]);
});

it('tells nobody when the answer stays the same', function (): void {
    [$holder, $own, $child] = alaFamily();
    PeopleFixtures::web($holder, stepUp: true);

    // The optional tick has nothing to do with listening.
    PeopleFixtures::form('post', "/app/people/{$own->id}/consents/signup_optional/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    expect(alaTold($own))->toBe([]);

    // Off alone already: withdrawing everything, and giving it back, leaves it off.
    alaSwitch($child, false);
    expect(alaTold($child))->toBe([false]);
    $this->clock->advance('1 minute');
    PeopleFixtures::form('post', "/app/people/{$child->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    $this->clock->advance('1 minute');
    alaAccept($holder, $child, 1);
    expect(alaAllowed($child))->toBeFalse()->and(alaTold($child))->toBe([false]);

    // Agreeing once more to what is agreed to already.
    $this->clock->advance('1 minute');
    alaAccept($holder, $own, 1);
    expect(alaTold($own))->toBe([]);
});

it('tells nobody of a change that is rolled back', function (): void {
    [$holder, $own, $child] = alaFamily();
    $version = alaPublish();
    ConsentFixtures::actor($holder);
    $moves = [
        fn () => app(RenewConsent::class)->handle($holder, $own->id, ['signup_required' => true], ['signup_required' => $version], 'bn'),
        fn () => app(RenewConsent::class)->handle($holder, $child->id, ['signup_required' => true], ['signup_required' => $version], 'bn'),
        fn () => app(WithdrawConsent::class)->handle($holder, $child->id, 'signup_optional'),
    ];

    foreach ($moves as $move) {
        try {
            DB::transaction(function () use ($move): void {
                $move();

                throw new RuntimeException('the outer work failed');
            });
        } catch (RuntimeException) {
            // The rows are gone with the transaction.
        }
    }

    expect([alaTold($own), alaTold($child)])->toBe([[], []]);
});
