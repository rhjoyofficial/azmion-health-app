<?php

declare(strict_types=1);

use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/* Walk of 26 Dec, L13: a refused setting named the raw keys. It names the settings as the page does, in the language of the page. */

beforeEach(function (): void {
    SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['ADM', 'ML']);
});

it('names the settings and not their keys when a value is refused, before and at the save', function (string $locale): void {
    $this->withCredentials()->withUnencryptedCookie('locale', $locale);
    // The one that offers too much is named, not only the one that is saved (second walk, N6).
    $names = '“'.__('settings_catalogue.vault.share_custom_max_hours.label', [], $locale).'” cannot be 48 hours: “'.__('settings_catalogue.vault.share_window_presets.label', [], $locale).'” would offer a share window (720 hours) longer than the longest one allowed (48 hours)';
    $value = ['value' => 48, 'scope' => 'global', 'scopeId' => null, 'expectedVersion' => 0, 'reason' => 'Shorter'];

    expect($this->postJson('/admin/settings/vault.share_custom_max_hours/preview', $value)->assertOk()->json('problems'))->toBe([$names]);
    $answer = $this->withHeaders(SettingsFixtures::inertia(url('/admin/settings/vault.share_custom_max_hours')))->put('/admin/settings/vault.share_custom_max_hours', $value);
    expect(PeopleFixtures::errors($answer))->toBe(['value' => $names]);
})->with(['en', 'bn']);

it('names the choices alone when they are what is saved', function (): void {
    $value = ['value' => [24, 1000], 'scope' => 'global', 'scopeId' => null, 'expectedVersion' => 0, 'reason' => 'Longer'];

    expect($this->postJson('/admin/settings/vault.share_window_presets/preview', $value)->assertOk()->json('problems'))
        ->toBe(['“Share window choices” would offer a share window (1000 hours) longer than the longest one allowed (720 hours)']);
});
