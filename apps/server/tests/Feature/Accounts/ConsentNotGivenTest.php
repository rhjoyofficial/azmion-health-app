<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\RecordConsentTicks;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Finding 1 of the final walk of WP-08 (FR-ACC-15): an optional consent left empty is kept as a row that says no, and was
 * read as "withdrawn" by somebody who never gave it. It reads "not given" until the person has given that text once;
 * after that a no is a withdrawal. The stored rows stay as they are, so the older ones read right too.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    ConsentFixtures::deletions();
});

/** A patient who left the optional box empty at sign-up. @return array{0: User, 1: Person} */
function cngPatient(): array
{
    $user = FlowsFixtures::patient(consent: false);
    $person = Person::query()->where('user_id', $user->id)->sole();
    ConsentFixtures::actor($user);
    app(RecordConsentTicks::class)->handle($user, $person->id, ['signup_required' => true, 'signup_optional' => false], ['signup_required' => 1, 'signup_optional' => 1], 'bn', 'signup', null);
    test()->clock->advance('1 minute');

    return [$user->refresh(), $person];
}

/** @return array<string, mixed> the props of the consent page, checked against the page contract */
function cngPage(Person $person): array
{
    [$component, $props] = PeopleFixtures::page("/app/people/{$person->id}/consents");
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([]);

    return $props;
}

/** @return list<string> the answers on the optional text, newest first */
function cngOptional(array $props): array
{
    return collect($props['records']['data'])->where('documentKey', 'signup_optional')->pluck('action')->values()->all();
}

function cngOptionalForm(Person $person, string $path, array $body = []): void
{
    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/{$path}", $body)->assertStatus(303)->assertSessionHasNoErrors();
    test()->clock->advance('1 minute');
}

it('calls an optional consent left empty not given, and withdrawn only after it was given once', function (): void {
    [$user, $person] = cngPatient();
    PeopleFixtures::web($user);

    $props = cngPage($person);
    expect(cngOptional($props))->toBe(['not_given'])
        ->and([$props['requiredGiven'], $props['optionalGiven']])->toBe([true, false])
        ->and($props['neverGiven'])->toBe(['required' => false, 'optional' => true])
        // The evidence row is the one it was.
        ->and(DB::table('consent_records')->where('person_id', $person->id)->orderBy('action')->pluck('action')->all())->toBe(['given', 'withdrawn']);

    cngOptionalForm($person, 'optional', ['ticks' => ['signup_optional' => true], 'versions' => ['signup_optional' => 1], 'shownLocale' => 'bn']);
    $props = cngPage($person);
    expect(cngOptional($props))->toBe(['given', 'not_given'])->and($props['neverGiven'])->toBe(['required' => false, 'optional' => false]);

    cngOptionalForm($person, 'signup_optional/withdraw');
    $props = cngPage($person);
    expect(cngOptional($props))->toBe(['withdrawn', 'given', 'not_given'])
        ->and($props['optionalGiven'])->toBeFalse()->and($props['neverGiven'])->toBe(['required' => false, 'optional' => false]);
});

it('reads the same for a dependant, whatever the manager gave for themself', function (): void {
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    PeopleFixtures::web($holder);
    expect(cngPage($child)['neverGiven'])->toBe(['required' => true, 'optional' => true]);

    cngOptionalForm($child, 'renew', ['ticks' => ['signup_required' => true, 'signup_optional' => false], 'versions' => ['signup_required' => 1, 'signup_optional' => 1], 'shownLocale' => 'bn']);

    $props = cngPage($child);
    expect(cngOptional($props))->toBe(['not_given'])->and($props['neverGiven'])->toBe(['required' => false, 'optional' => true])
        ->and(cngPage($own)['neverGiven'])->toBe(['required' => false, 'optional' => false]);
});

it('says the same in the app', function (): void {
    [$user] = cngPatient();

    $rows = PeopleFixtures::api('GET', '/api/v1/me/consents', [], PeopleFixtures::app($user))->assertOk()->json('data');

    expect(collect($rows)->pluck('action', 'document_key')->sortKeys()->all())->toBe(['signup_optional' => 'not_given', 'signup_required' => 'given']);
});

it('says the same in the consent log of the staff', function (): void {
    [, $person] = cngPatient();
    AccessFixtures::signIn(AccessFixtures::staff(['ADM'], 'Sadia Support'), stepUp: false);
    $found = $this->withHeaders(SettingsFixtures::inertia('http://localhost/admin/consent-log'))->post('/admin/consent-log/search', ['person_id' => $person->id]);
    $this->flushHeaders();

    $rows = $this->withHeaders(SettingsFixtures::inertia())->get((string) $found->assertStatus(303)->headers->get('Location'))->assertOk()->json('props.records.data');

    expect(collect($rows)->pluck('action', 'documentKey')->sortKeys()->all())->toBe(['signup_optional' => 'not_given', 'signup_required' => 'given']);
});

it('says the same in the copy of the data', function (): void {
    [$user, $person] = cngPatient();
    DB::table('persons')->where('id', $person->id)->update(['preferred_language' => 'en']);

    [, $job] = RightsFixtures::export($user, $person->refresh());
    $summary = RightsFixtures::zip((string) $job->file_id)['summary.html'];
    RightsFixtures::cleanFiles();

    expect($summary)->toContain('not given')->and($summary)->not->toContain('withdrawn');
});

it('has the words in both languages', function (): void {
    foreach (['bn', 'en'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path("json/accounts/{$locale}.json")), true);
        $export = json_decode((string) file_get_contents(lang_path("json/accounts_export/{$locale}.json")), true);
        expect($words['accounts.consent.not_given'] ?? null)->toBeString()
            ->and($words['accounts.admin.log.action.not_given'] ?? null)->toBeString()
            ->and($export['accounts_export.value.action.not_given'] ?? null)->toBeString();
    }
});
