<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;

function uiLocaleDefine(string $key, string $type, mixed $default): void
{
    DB::table('setting_definitions')->insert([
        'key' => $key, 'group' => explode('.', $key)[0], 'type' => $type,
        'default_value' => json_encode($default, JSON_THROW_ON_ERROR),
        'scope_types' => '{global}', 'edit_permission' => 'settings.edit', 'takes_effect' => 'now',
        'is_sensitive' => false, 'description_en' => 'WP-06 test',
    ]);
}

function uiLocaleOf(TestResponse $response): string
{
    preg_match('#<html lang="([a-z]+)"#', (string) $response->getContent(), $match);

    return $match[1] ?? 'none';
}

beforeEach(function (): void {
    // A patient page of the web group; `/` is the website's redirect now (plan-WP-10 decision 5).
    Route::middleware('web')->get('/_ui-test/page', fn () => Inertia::render('website/error'));
    Route::middleware('web')->get('/_ui-test/admin', fn () => Inertia::render('website/error'))->defaults('surface', 'admin');
    Route::middleware('web')->get('/_ui-test/console', fn () => Inertia::render('website/error'))->defaults('surface', 'console');
    Route::middleware('web')->get('/_ui-test/lite', fn () => Inertia::render('website/error'))->defaults('surface', 'lite');
});

it('defaults patient pages to Bangla and staff pages to English', function (): void {
    expect(uiLocaleOf($this->get('/_ui-test/page')))->toBe('bn')
        ->and(uiLocaleOf($this->get('/_ui-test/admin')))->toBe('en')
        ->and(uiLocaleOf($this->get('/_ui-test/console')))->toBe('en')
        ->and(uiLocaleOf($this->get('/_ui-test/lite')))->toBe('en');
});

it('lets the locale cookie win over the surface default', function (): void {
    expect(uiLocaleOf($this->withUnencryptedCookie('locale', 'en')->get('/_ui-test/page')))->toBe('en')
        ->and(uiLocaleOf($this->withUnencryptedCookie('locale', 'bn')->get('/_ui-test/admin')))->toBe('bn');
});

it('ignores an unsupported cookie value', function (): void {
    expect(uiLocaleOf($this->withUnencryptedCookie('locale', 'fr')->get('/_ui-test/page')))->toBe('bn')
        ->and(uiLocaleOf($this->withUnencryptedCookie('locale', '"><script>')->get('/_ui-test/admin')))->toBe('en');
});

it('ignores the users.locale column default for now: a staff user gets English on admin (R1)', function (): void {
    $staff = User::factory()->kind('staff')->create();

    expect(uiLocaleOf($this->actingAs($staff)->get('/_ui-test/admin')))->toBe('en');
});

it('follows the surface default settings', function (): void {
    uiLocaleDefine('lang.patient_default', 'enum', 'en');
    uiLocaleDefine('lang.staff_default', 'enum', 'bn');

    expect(uiLocaleOf($this->get('/_ui-test/page')))->toBe('en')
        ->and(uiLocaleOf($this->get('/_ui-test/admin')))->toBe('bn');
});

it('sets the application locale, so __() answers in the page language', function (): void {
    Route::middleware('web')->get('/_ui-test/locale-now', fn () => app()->getLocale());

    expect($this->get('/_ui-test/locale-now')->getContent())->toBe('bn')
        ->and($this->withUnencryptedCookie('locale', 'en')->get('/_ui-test/locale-now')->getContent())->toBe('en');
});

it('respects lang.enabled: a language that is off is never used (R14)', function (): void {
    uiLocaleDefine('lang.enabled', 'text_list', ['en']);

    expect(uiLocaleOf($this->get('/_ui-test/page')))->toBe('en')
        ->and(uiLocaleOf($this->withUnencryptedCookie('locale', 'bn')->get('/_ui-test/page')))->toBe('en');

    $this->from('/')->post('/locale', ['locale' => 'bn'])->assertSessionHasErrors('locale')->assertCookieMissing('locale');
});

it('switches the language with POST /locale: validated, cookie for a year, back to the page', function (): void {
    $response = $this->from('/somewhere')->post('/locale', ['locale' => 'en']);

    $response->assertRedirect('/somewhere')->assertPlainCookie('locale', 'en');

    $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === 'locale');
    expect($cookie->getExpiresTime())->toBeGreaterThan(time() + 360 * 24 * 3600)
        // plan-WP-10 decision 6: the website's language link writes the same cookie in the browser, so it is not HttpOnly
        // and has the path and SameSite of that script write.
        ->and($cookie->isHttpOnly())->toBeFalse()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getDomain())->toBeNull()
        ->and($cookie->getSameSite())->toBe('lax');

    $this->from('/')->post('/locale', ['locale' => 'fr'])->assertSessionHasErrors('locale');
    $this->from('/')->post('/locale', [])->assertSessionHasErrors('locale');
});

it('accepts POST only, inside the web group (session and CSRF), throttled to 30 a minute', function (): void {
    $route = Route::getRoutes()->getByName('locale.update');

    expect($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain('web')
        ->and($route->gatherMiddleware())->toContain('throttle:30,1');

    $this->get('/locale')->assertStatus(405);

    for ($i = 0; $i < 30; $i++) {
        $this->from('/')->post('/locale', ['locale' => 'en'])->assertRedirect('/');
    }
    $this->from('/')->post('/locale', ['locale' => 'en'])->assertStatus(429);
});
