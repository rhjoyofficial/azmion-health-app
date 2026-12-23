<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\UiPreferences;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Tests\Support\AccessFixtures;

/*
 * plan-WP-08 decision 10, the reading half: per display choice the cookie of this browser, then what the signed-in person
 * chose (only a column named in `users.ui_chosen`: every column has a database default, which nobody chose), then the
 * surface default setting, then the built-in one.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    foreach (['patient', 'admin'] as $surface) {
        Route::middleware('web')->get("/_prefs-test/{$surface}", fn () => Inertia::render('website/holding'))->defaults('surface', $surface);
    }
});

/** @param array<string, mixed> $columns @param list<string> $chosen */
function uprUser(array $columns, array $chosen): User
{
    return User::factory()->create([...$columns, 'ui_chosen' => $chosen]);
}

/** @return array<string, mixed> the `prefs` shared prop */
function uprPrefs(string $surface = 'patient'): array
{
    return test()->get("/_prefs-test/{$surface}")->assertOk()->viewData('page')['props']['prefs'];
}

function uprSet(string $key, mixed $value): void
{
    app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'Test');
}

it('reads each choice the person made, on any browser', function (): void {
    $this->actingAs(uprUser(['locale' => 'en', 'digits' => 'bangla', 'large_text' => true, 'low_data_mode' => true], ['locale', 'digits', 'large_text', 'low_data_mode']));

    expect(uprPrefs())->toMatchArray(['locale' => 'en', 'digits' => 'bangla', 'large_text' => true, 'low_data' => true]);
});

it('never reads a column nobody chose: the setting speaks', function (): void {
    uprSet('lang.digits', 'bangla');
    uprSet('ui.large_text_default', true);
    uprSet('low_data.default_on', true);
    $this->actingAs(uprUser(['locale' => 'en', 'digits' => 'latin', 'large_text' => false, 'low_data_mode' => false], []));

    expect(uprPrefs())->toMatchArray(['locale' => 'bn', 'digits' => 'bangla', 'large_text' => true, 'low_data' => true]);
});

it('decides field by field', function (): void {
    uprSet('ui.large_text_default', true);
    $this->actingAs(uprUser(['locale' => 'en', 'digits' => 'bangla', 'large_text' => false, 'low_data_mode' => true], ['digits', 'large_text']));

    expect(uprPrefs())->toMatchArray(['locale' => 'bn', 'digits' => 'bangla', 'large_text' => false, 'low_data' => false]);
});

it('lets the cookie of this browser win over the saved choice', function (): void {
    $this->actingAs(uprUser(['locale' => 'en', 'large_text' => true, 'low_data_mode' => true], ['locale', 'large_text', 'low_data_mode']));
    $this->withUnencryptedCookies([UiPreferences::LOCALE_COOKIE => 'bn', UiPreferences::LARGE_TEXT_COOKIE => '0', UiPreferences::LOW_DATA_COOKIE => '0']);

    expect(uprPrefs())->toMatchArray(['locale' => 'bn', 'large_text' => false, 'low_data' => false]);
});

it('follows the saved language on a staff surface too', function (): void {
    $this->actingAs(User::factory()->kind('staff')->create(['locale' => 'bn', 'ui_chosen' => ['locale']]));

    expect(uprPrefs('admin')['locale'])->toBe('bn');
});

it('drops a saved language that is no longer enabled', function (): void {
    uprSet('lang.enabled', ['bn']);
    $this->actingAs(uprUser(['locale' => 'en'], ['locale']));

    expect(uprPrefs()['locale'])->toBe('bn');
});

it('keeps the defaults for a guest and for a request without a session', function (): void {
    expect(uprPrefs())->toMatchArray(['locale' => 'bn', 'digits' => 'latin', 'large_text' => false, 'low_data' => false])
        ->and(UiPreferences::for(Request::create('/anything'))->locale())->toBe('bn');
});
