<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Illuminate\Support\Facades\DB;
use Tests\Support\FlowsFixtures;

// The saved language and text size of a person go into the cookies of the browser at the sign-in. A cookie beats the saved choice
// (UiPreferences), so without that the choice of whoever used this browser before stood in the way of one's own.

beforeEach(function (): void {
    FlowsFixtures::boot();
});

/** @param list<string> $chosen */
function savedChoices(string $userId, string $locale, bool $large, array $chosen): void
{
    DB::table('users')->where('id', $userId)->update([
        'locale' => $locale, 'large_text' => $large, 'low_data_mode' => true, 'ui_chosen' => '{'.implode(',', $chosen).'}',
    ]);
}

it('brings the saved language and text size, over those of whoever sat here before', function (array $roles, string $prefix): void {
    $user = $roles === ['PAT'] ? FlowsFixtures::patient() : FlowsFixtures::login($roles);
    savedChoices($user->id, 'en', true, ['locale', 'large_text']);
    $this->withUnencryptedCookies(['locale' => 'bn', 'dorodi_large_text' => '0']);

    $answer = FlowsFixtures::webSignIn($user, $prefix)->assertRedirect('/'.$prefix);

    $answer->assertPlainCookie('locale', 'en')->assertPlainCookie('dorodi_large_text', '1');
    // The switches of the website write the same two by script.
    expect($answer->getCookie('locale', false)->isHttpOnly())->toBeFalse()
        ->and($answer->getCookie('dorodi_large_text', false)->isHttpOnly())->toBeFalse();
})->with([[['PAT'], 'app'], [['OPS'], 'admin']]);

it('brings a text size that was switched off as well', function (): void {
    $user = FlowsFixtures::patient();
    savedChoices($user->id, 'bn', false, ['large_text']);

    FlowsFixtures::webSignIn($user, 'app')->assertPlainCookie('dorodi_large_text', '0')->assertCookieMissing('locale');
});

it('leaves the browser alone where nothing was chosen: a column default is no choice', function (): void {
    $user = FlowsFixtures::patient();
    savedChoices($user->id, 'en', true, []);

    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app')
        ->assertCookieMissing('locale')->assertCookieMissing('dorodi_large_text')->assertCookieMissing('dorodi_low_data');
});

it('never brings low data: that belongs to the line and the device', function (): void {
    $user = FlowsFixtures::patient();
    savedChoices($user->id, 'en', true, ['locale', 'low_data_mode']);

    FlowsFixtures::webSignIn($user, 'app')->assertPlainCookie('locale', 'en')->assertCookieMissing('dorodi_low_data');
});

it('brings no language that is switched off', function (): void {
    app(SettingsService::class)->asSystem()->set('lang.enabled', ['bn'], SettingScope::global(), 'Test');
    $user = FlowsFixtures::patient();
    savedChoices($user->id, 'en', true, ['locale', 'large_text']);

    FlowsFixtures::webSignIn($user, 'app')->assertPlainCookie('dorodi_large_text', '1')->assertCookieMissing('locale');
});

it('brings nothing before the sign-in is finished', function (): void {
    $user = FlowsFixtures::patient();
    savedChoices($user->id, 'en', true, ['locale', 'large_text']);

    FlowsFixtures::webSignIn($user, 'app', pin: null)->assertRedirect('/app/sign-in/second-step')
        ->assertCookieMissing('locale')->assertCookieMissing('dorodi_large_text');
});
