<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\SignIn\WebSignIn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * A consent row names the text the person read (FR-ACC-06, FR-ACC-08, plan-WP-08 decision 25; review of group C, H1).
 * There is one text for each key, version AND language, and the language of a page is not the language of the account:
 * it follows the cookie on the website and Accept-Language in the app. So the page or the app sends the language it
 * showed, `shownLocale`, beside `versions`; the server looks up exactly key + version + that language and never falls
 * back to the language of the account or of the request.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->deletions = ConsentFixtures::deletions();
});

/** A holder whose account language is Bangla, with a dependant; a new required text waits for both. @return array{0: User, 1: Person, 2: Person, 3: int} */
function shlFamily(): array
{
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    FlowsFixtures::consent($holder, $child->id);
    test()->clock->advance('1 minute');
    $version = AccountsFlowsFixtures::publishNewVersion();
    $holder->forceFill(['locale' => 'bn', 'consent_check_due' => true])->save();
    test()->clock->advance('1 minute');

    return [$holder->refresh(), $own, $child, $version];
}

/** @return array<string, mixed> what a page or the app sends for the required text it showed in this language */
function shlBody(int $version, string $shown): array
{
    return ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => $shown];
}

/** @param array<string, string> $headers @return array<string, string> */
function shlKeyed(array $headers): array
{
    return [...$headers, 'Idempotency-Key' => (string) Str::uuid7()];
}

/** The page of the website in this language: the interface language of a browser is its cookie. */
function shlLanguage(string $locale): void
{
    test()->withUnencryptedCookie('locale', $locale);
}

/** A web sign-up of a new number up to the tick page. */
function shlSignUp(): string
{
    $phone = FlowsFixtures::phone();
    test()->post('/app/sign-in/code', ['phone' => $phone]);
    test()->post('/app/sign-in/verify', ['code' => FlowsFixtures::code($phone)])->assertRedirect('/app/sign-up/consent');

    return $phone;
}

/** @param array<string, mixed> $change @return array<string, mixed> the details step of the web sign-up */
function shlDetails(array $change = []): array
{
    return [...collect(AccountsFlowsFixtures::registerBody('x', ['birth_date' => '12/04/1990']))->except(['ticket', 'ticks', 'versions', 'shownLocale'])->all(), ...$change];
}

/** @return list<string> the languages of the texts the sign-up rows of the newest account name */
function shlSignUpLocales(): array
{
    return ConsentFixtures::rows((string) DB::table('persons')->orderByDesc('created_at')->orderByDesc('id')->value('id'))->pluck('locale')->all();
}

/** One of the eight doors that take a consent on a shown text. @param array<string, mixed> $change a null takes the field out */
function shlDoor(string $door, array $change): TestResponse
{
    [$holder, , $child, $version] = shlFamily();
    $drop = fn (array $body): array => array_filter([...$body, ...$change], fn (mixed $value): bool => $value !== null);
    $body = $drop(shlBody($version, 'bn'));
    if (str_starts_with($door, 'web renew')) {
        PeopleFixtures::web($holder);
        $url = $door === 'web renew, own' ? '/app/consent/renew' : "/app/people/{$child->id}/consents/renew";

        return test()->postJson($url, $body);
    }
    if (str_starts_with($door, 'app renew')) {
        $url = $door === 'app renew, own' ? '/api/v1/me/consents' : "/api/v1/profiles/{$child->id}/consents";

        $headers = shlKeyed(PeopleFixtures::app($holder));
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        // Not PeopleFixtures::api(): it adds a missing language as the app does, and this door must send exactly $body.
        return test()->postJson($url, $body, $headers);
    }
    if ($door === 'web sign-up') {
        shlSignUp();

        return test()->postJson('/app/sign-up/consent', $drop(['ticks' => ['signup_required' => true], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn']));
    }
    if ($door === 'app sign-up') {
        return test()->postJson('/api/v1/auth/register', $drop(AccountsFlowsFixtures::registerBody(AccountsFlowsFixtures::signUpTicket()[1])));
    }
    if ($door === 'web sign-in gate') {
        FlowsFixtures::webSignIn($holder, 'app')->assertRedirect('/app/sign-in/gates/consent');

        return test()->postJson('/app/sign-in/gates/consent', $body);
    }

    return test()->postJson('/api/v1/auth/gates/consent', ['ticket' => (string) FlowsFixtures::apiSignIn($holder)->json('ticket'), ...$body]);
}

const SHL_DOORS = ['web renew, own', 'web renew, dependant', 'app renew, own', 'app renew, dependant', 'web sign-up', 'app sign-up', 'web sign-in gate', 'app sign-in gate'];

it('writes the consent of the own person on the text the page showed, whatever the language of the account', function (): void {
    [$holder, $own, , $version] = shlFamily();
    PeopleFixtures::web($holder);
    shlLanguage('en');
    $props = json_decode((string) json_encode(PeopleFixtures::visit('/app/consent/renew')->assertOk()->viewData('page')), true)['props'];
    expect($props['documents'][0]['title'])->toBe(ConsentFixtures::document('signup_required', 'en')->title)
        ->and($props['documents'][0]['locale'] ?? 'no language on the document')->toBe('en');

    PeopleFixtures::form('post', '/app/consent/renew', shlBody($version, 'en'), '/app/consent/renew')->assertRedirect()->assertSessionHasNoErrors();

    $row = ConsentFixtures::last($own->id);
    expect([$row->version, $row->locale, $row->consent_document_id])->toBe([$version, 'en', ConsentFixtures::document('signup_required', 'en')->id]);
});

it('writes the consent of a dependant on the text the page showed, not on the text of the giver\'s language', function (): void {
    [$holder, , $child, $version] = shlFamily();
    PeopleFixtures::web($holder);
    shlLanguage('en');
    $url = "/app/people/{$child->id}/consents/renew";
    [, $props] = PeopleFixtures::page($url);
    expect($props['documents'][0]['title'])->toBe(ConsentFixtures::document('signup_required', 'en')->title)
        ->and($props['documents'][0]['locale'] ?? 'no language on the document')->toBe('en');

    PeopleFixtures::form('post', $url, shlBody($version, 'en'), $url)->assertStatus(303)->assertSessionHasNoErrors();

    $row = ConsentFixtures::last($child->id);
    expect([$row->version, $row->locale, $row->given_by_user_id])->toBe([$version, 'en', $holder->id]);
});

it('writes the consent of the app on the text the app was given', function (): void {
    [$holder, $own, $child, $version] = shlFamily();
    $headers = PeopleFixtures::app($holder);   // Accept-Language: en
    $shown = collect(PeopleFixtures::api('GET', '/api/v1/consent-texts/current', [], $headers)->assertOk()->json('data'))->firstWhere('key', 'signup_required');
    expect($shown['title'])->toBe(ConsentFixtures::document('signup_required', 'en')->title)
        ->and($shown['locale'] ?? 'no language on the document')->toBe('en');

    PeopleFixtures::api('POST', '/api/v1/me/consents', shlBody($version, 'en'), shlKeyed($headers))->assertCreated()->assertJsonPath('data.0.locale', 'en');
    PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/consents", shlBody($version, 'en'), shlKeyed($headers))->assertCreated()->assertJsonPath('data.0.locale', 'en');

    expect([ConsentFixtures::last($own->id)->locale, ConsentFixtures::last($child->id)->locale])->toBe(['en', 'en']);
});

it('believes the page and not the request: the browser may have changed its language since the page was drawn', function (): void {
    [$holder, $own, , $version] = shlFamily();
    PeopleFixtures::web($holder);
    shlLanguage('bn');
    PeopleFixtures::visit('/app/consent/renew')->assertOk();
    // Another tab of the same browser switches to English; the person agrees on the Bangla page.
    shlLanguage('en');

    PeopleFixtures::form('post', '/app/consent/renew', shlBody($version, 'bn'), '/app/consent/renew')->assertRedirect()->assertSessionHasNoErrors();

    expect(ConsentFixtures::last($own->id)->locale)->toBe('bn');
});

it('believes the page and not the request for a dependant too', function (): void {
    [$holder, , $child, $version] = shlFamily();
    PeopleFixtures::web($holder);
    $url = "/app/people/{$child->id}/consents/renew";
    shlLanguage('bn');
    PeopleFixtures::visit($url)->assertOk();
    shlLanguage('en');

    PeopleFixtures::form('post', $url, shlBody($version, 'bn'), $url)->assertStatus(303)->assertSessionHasNoErrors();

    expect(ConsentFixtures::last($child->id)->locale)->toBe('bn');
});

it('writes the sign-up of the app on the text the app was given, not on the language chosen in the details form', function (): void {
    [, $ticket] = AccountsFlowsFixtures::signUpTicket();

    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket, ['shownLocale' => 'en', 'language' => 'bn']), ['Accept-Language' => 'en'])->assertCreated();

    expect(shlSignUpLocales())->toBe(['en', 'en']);
});

it('keeps the language of the tick page to the details page, through a language switch between the two', function (string $shown, string $then): void {
    shlLanguage($shown);
    shlSignUp();
    $page = json_decode((string) json_encode($this->get('/app/sign-up/consent')->assertOk()->viewData('page')), true)['props'];
    expect(array_column($page['documents'], 'title', 'key')['signup_required'])->toBe(ConsentFixtures::document('signup_required', $shown)->title);
    $this->post('/app/sign-up/consent', ['ticks' => ['signup_required' => true, 'signup_optional' => false], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => $shown])
        ->assertRedirect('/app/sign-up/details');

    // The person switches the language on the details page and picks it for the account as well.
    shlLanguage($then);
    $this->get('/app/sign-up/details')->assertOk();
    $this->post('/app/sign-up/details', shlDetails(['language' => $then]))->assertRedirect('/app');

    expect(shlSignUpLocales())->toBe([$shown, $shown])
        ->and(DB::table('users')->where('account_kind', 'patient')->orderByDesc('created_at')->orderByDesc('id')->value('locale'))->toBe($then);
})->with(['read in English, account in Bangla' => ['en', 'bn'], 'read in Bangla, account in English' => ['bn', 'en']]);

it('takes no language with the details of the web sign-up, and goes back to the ticks when none was kept', function (): void {
    shlSignUp();
    $ticks = ['ticks' => ['signup_required' => true], 'versions' => AccountsFlowsFixtures::versions()];
    $this->post('/app/sign-up/consent', [...$ticks, 'shownLocale' => 'bn'])->assertRedirect('/app/sign-up/details');
    $this->postJson('/app/sign-up/details', shlDetails(['shownLocale' => 'en']))->assertStatus(422)->assertJsonStructure(['errors' => ['shownLocale']]);

    // A sign-up begun before this field existed (its ticks wait in the session without a language).
    $this->withSession([WebSignIn::SIGN_UP_TICKS => $ticks])->post('/app/sign-up/details', shlDetails())->assertRedirect('/app/sign-up/consent');
    expect(DB::table('persons')->count())->toBe(0);
    $this->get('/app/sign-up/details')->assertRedirect('/app/sign-up/consent');
});

it('takes no consent without the language of the text (422) and writes nothing', function (string $door): void {
    $answer = shlDoor($door, ['shownLocale' => null]);

    $answer->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['shownLocale']]);
    // The four sign-up rows of the family, the family, and the flag of the holder: what shlFamily() made.
    expect([DB::table('consent_records')->count(), DB::table('persons')->count(), DB::table('users')->where('consent_check_due', true)->count()])->toBe([4, 2, 1]);
})->with(SHL_DOORS);

it('takes no consent on a language that is not published (422) and writes nothing', function (string $door, mixed $shown): void {
    $answer = shlDoor($door, ['shownLocale' => $shown]);
    $answer->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['shownLocale']]);
    expect(DB::table('consent_records')->count())->toBe(4);
})->with(SHL_DOORS)->with(['a language of no text' => ['fr'], 'no word' => [['bn']]]);

it('never takes the text of another language in its place: the words the person read are not published any more', function (): void {
    [$holder, $own, $child, $version] = shlFamily();
    DB::table('consent_documents')->where('locale', 'en')->where('status', 'published')->update(['status' => 'retired']);
    PeopleFixtures::web($holder);
    $before = DB::table('consent_records')->count();

    foreach (['/app/consent/renew', "/app/people/{$child->id}/consents/renew"] as $url) {
        $answer = PeopleFixtures::form('post', $url, shlBody($version, 'en'), $url);
        expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['shownLocale']);
    }

    expect(DB::table('consent_records')->count())->toBe($before)
        ->and(app(ConsentStatus::class)->isCurrentFor($own->id))->toBeFalse();
});

it('names the text in the language of the request where no text is shown: a withdrawal and the AI listening switch', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $user->forceFill(['locale' => 'bn'])->save();
    PeopleFixtures::web($user->refresh(), stepUp: true);
    shlLanguage('en');

    $locales = [];
    PeopleFixtures::form('put', "/app/people/{$person->id}/ai-listening", ['enabled' => false])->assertStatus(303)->assertSessionHasNoErrors();
    $locales[] = ConsentFixtures::last($person->id)->locale;
    $this->clock->advance('1 minute');
    PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_required/withdraw")->assertStatus(303)->assertSessionHasNoErrors();
    $locales[] = ConsentFixtures::last($person->id)->locale;

    expect($locales)->toBe(['en', 'en']);
});
