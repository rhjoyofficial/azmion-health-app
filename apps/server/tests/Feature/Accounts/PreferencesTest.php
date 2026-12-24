<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 10: SavePreferences keeps the display choices of every account kind on the users row, one route a
 * surface and one on the API, and marks each field as really chosen (`ui_chosen`). What the pages then show is
 * UiPreferencesTest's.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** Signed in on a web surface. @return array{0: User, 1: string} the account and its preferences route */
function prefSignedIn(string $surface): array
{
    if ($surface === 'app') {
        [$user] = PeopleFixtures::patient();
        PeopleFixtures::web($user);

        return [$user, '/app/account/preferences'];
    }
    $user = FactorsFixtures::user([$surface === 'console' ? 'DOC' : 'OPS']);
    test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, $surface === 'console' ? Surface::Console : Surface::Admin));

    return [$user, "/{$surface}/account/preferences"];
}

/** @return array{locale: string, digits: string, low_data_mode: bool, large_text: bool, chosen: list<string>} */
function prefRow(User $user): array
{
    $row = DB::table('users')->where('id', $user->id)->first(['locale', 'digits', 'low_data_mode', 'large_text', 'ui_chosen']);
    $chosen = array_values(array_filter(explode(',', trim((string) $row->ui_chosen, '{}'))));
    sort($chosen);

    return ['locale' => $row->locale, 'digits' => $row->digits, 'low_data_mode' => $row->low_data_mode, 'large_text' => $row->large_text, 'chosen' => $chosen];
}

it('opens the preferences tab with exactly the props of the contract', function (): void {
    prefSignedIn('app');

    [$component, $props] = PeopleFixtures::page('/app/account/preferences');

    expect($component)->toBe('patient/account/preferences')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['actions'])->toBe(['save' => '/app/account/preferences']);
});

it('saves the four choices on each surface and marks them chosen, with no audit row', function (string $surface): void {
    [$user, $url] = prefSignedIn($surface);
    $audits = DB::table('audit_logs')->count();

    PeopleFixtures::form('put', $url, ['locale' => 'en', 'digits' => 'bangla', 'large_text' => true, 'low_data_mode' => true])
        ->assertStatus(303)->assertSessionHasNoErrors();

    expect(prefRow($user))->toBe([
        'locale' => 'en', 'digits' => 'bangla', 'low_data_mode' => true, 'large_text' => true,
        'chosen' => ['digits', 'large_text', 'locale', 'low_data_mode'],
    ])->and(DB::table('audit_logs')->count())->toBe($audits);
})->with(['app', 'console', 'admin']);

it('marks only the fields that were sent, also when the value is the default, and keeps earlier marks', function (): void {
    [$user, $url] = prefSignedIn('app');

    PeopleFixtures::form('put', $url, ['digits' => 'latin'])->assertSessionHasNoErrors();
    expect(prefRow($user)['chosen'])->toBe(['digits']);

    PeopleFixtures::form('put', $url, ['large_text' => false])->assertSessionHasNoErrors();
    PeopleFixtures::form('put', $url, ['digits' => 'bangla'])->assertSessionHasNoErrors();
    expect(prefRow($user))->toMatchArray(['digits' => 'bangla', 'large_text' => false, 'chosen' => ['digits', 'large_text']]);
});

it('gives this browser the saved choices too, so an older cookie does not hide them', function (): void {
    [, $url] = prefSignedIn('app');

    $answer = PeopleFixtures::form('put', $url, ['locale' => 'en', 'large_text' => true, 'low_data_mode' => false]);

    $answer->assertPlainCookie('locale', 'en')->assertPlainCookie('dorodi_large_text', '1')->assertPlainCookie('dorodi_low_data', '0');
    // The page's own switches write these two by script.
    expect($answer->getCookie('dorodi_low_data', false)->isHttpOnly())->toBeFalse()
        ->and($answer->getCookie('dorodi_large_text', false)->isHttpOnly())->toBeFalse();
});

it('refuses a value off the list, on its field, and saves nothing', function (array $data, string $field): void {
    [$user, $url] = prefSignedIn('app');

    $answer = PeopleFixtures::form('put', $url, ['digits' => 'bangla', ...$data]);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(prefRow($user)['chosen'])->toBe([]);
})->with([
    'language' => [['locale' => 'fr'], 'locale'],
    'digits' => [['digits' => 'roman'], 'digits'],
    'large text' => [['large_text' => 'big'], 'large_text'],
    'low data' => [['low_data_mode' => 'on please'], 'low_data_mode'],
]);

it('refuses a language that is switched off', function (): void {
    app(SettingsService::class)->asSystem()->set('lang.enabled', ['bn'], SettingScope::global(), 'Test');
    [$user, $url] = prefSignedIn('app');

    $answer = PeopleFixtures::form('put', $url, ['locale' => 'en']);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['locale'])->and(prefRow($user)['chosen'])->toBe([]);
});

it('saves from both apps on PATCH /me/preferences and answers the saved choices', function (string $role, string $ability): void {
    [$user] = $role === 'PAT' ? PeopleFixtures::patient() : [FactorsFixtures::user([$role])];
    $headers = ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($user, [$ability]), 'Accept-Language' => 'en'];

    PeopleFixtures::api('PATCH', '/api/v1/me/preferences', ['locale' => 'en', 'low_data_mode' => true], $headers)->assertOk()
        ->assertExactJson(['locale' => 'en', 'digits' => 'latin', 'low_data_mode' => true, 'large_text' => false, 'chosen' => ['locale', 'low_data_mode']]);
    PeopleFixtures::api('PATCH', '/api/v1/me/preferences', ['locale' => 'xx'], $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect(prefRow($user)['chosen'])->toBe(['locale', 'low_data_mode']);
})->with([['PAT', 'app:patient'], ['DOC', 'app:doctor']]);

it('is closed to guests, to another surface and to a token of neither app', function (): void {
    $this->put('/app/account/preferences', ['locale' => 'en'])->assertRedirect('/app/sign-in');
    $this->putJson('/admin/account/preferences', ['locale' => 'en'])->assertUnauthorized();

    [$user] = prefSignedIn('app');
    expect(PeopleFixtures::form('put', '/admin/account/preferences', ['locale' => 'en'])->getStatusCode())->toBeGreaterThanOrEqual(300);
    PeopleFixtures::api('PATCH', '/api/v1/me/preferences', ['locale' => 'en'],
        ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($user, ['something:else'])])->assertForbidden();

    expect(prefRow($user)['chosen'])->toBe([])->and(DeviceSession::query()->count())->toBeGreaterThan(0);
});
