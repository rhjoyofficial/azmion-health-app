<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;

// R15 (plan-WP-06): web errors render the kit's ErrorPage through Inertia, in the page language,
// with the shared props; a 419 goes back with a notice; a 403 inside a partial reload stays a
// plain 403 so the list shows the "no permission" block in place. JSON and the developer page
// (local with debug) are untouched.

beforeEach(function (): void {
    $this->withoutVite();

    Route::middleware('web')->group(function (): void {
        Route::get('/_errors/forbidden', fn () => abort(403));
        Route::get('/_errors/broken', fn () => throw new RuntimeException('boom'));
        Route::get('/_errors/down', fn () => abort(503));
        Route::post('/_errors/expired', fn () => throw new TokenMismatchException);
    });
    Route::getRoutes()->refreshNameLookups();
});

it('renders the error page for each status, with the shared props', function (string $url, int $status): void {
    $this->get($url)
        ->assertStatus($status)
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('status', $status)
            ->has('prefs.locale')
            ->has('brand')
            ->etc());
})->with([
    'not found (outside every route, under a signed-in area; elsewhere the website answers, SiteNotFoundTest)' => ['/app/no-such-page', 404],
    'no permission' => ['/_errors/forbidden', 403],
    'server error' => ['/_errors/broken', 500],
    'unavailable' => ['/_errors/down', 503],
]);

it('renders it in the page language', function (): void {
    $this->withUnencryptedCookie('locale', 'bn')
        ->get('/app/no-such-page')
        ->assertInertia(fn (Assert $page) => $page->where('prefs.locale', 'bn')->etc());
});

it('keeps a 403 inside a partial reload a plain 403, for the in-place block', function (): void {
    $response = $this->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'admin/items',
        'X-Inertia-Partial-Data' => 'items',
    ])->get('/_errors/forbidden');

    $response->assertForbidden();
    expect($response->headers->has('X-Inertia'))->toBeFalse();
});

it('sends an expired page back with a notice instead of an error modal', function (): void {
    $this->from('/settings')
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/_errors/expired')
        ->assertRedirect('/settings')
        ->assertSessionHas(SessionKey::FLASH_DATA.'.toast', [
            'type' => 'error',
            'message' => __('feedback.error_page.419.message'),
        ]);
});

// Inertia calls a 303 without errors a success: the page would say "saved" and close its form for a write
// that the token check stopped. The key has no words: the notice above is the one place that says it.
it('tells the page of an expired form that nothing was done', function (): void {
    $this->from('/settings')
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/_errors/expired')
        ->assertRedirect('/settings')
        ->assertSessionHasErrors(['expired' => '']);

    foreach (['bn', 'en'] as $locale) {
        expect(trans('feedback.error_page.419.message', [], $locale))->toContain($locale === 'bn' ? 'শেষ কাজটি হয়নি' : 'Your last step was not done');
    }
});

it('leaves JSON errors as JSON', function (): void {
    $this->getJson('/no-such-page')->assertNotFound()->assertJsonStructure(['message']);
    // Under /api/v1 the JSON is a problem (spec/05 1.4; ApiErrorContractTest), never the error page.
    $this->get('/api/v1/no-such-thing')->assertNotFound()->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'not_found');
});

it('leaves the developer error page alone on a local machine with debug on', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    config(['app.debug' => true]);

    $response = $this->get('/_errors/broken')->assertStatus(500);

    // Laravel's own page, not the Inertia root view.
    expect($response->original)->not->toBeInstanceOf(View::class);
});

// Verifier round 1, LOW 5: an error page shares the same five user keys as every page (plan-WP-07 decision 34).
it('shares exactly the allow-listed user keys on an error page', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/_errors/forbidden')
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('auth.user', fn ($user): bool => array_keys(collect($user)->all()) === ['id', 'name', 'account_kind', 'roles', 'active_role'])
            ->etc());
});

// Verifier round 1, LOW 4: when the settings cannot be read (database gone), the error page still
// renders with the design defaults instead of failing inside the error handler.
it('renders the error page with design defaults when the settings cannot be read', function (): void {
    Log::spy();
    DB::statement('ALTER TABLE setting_definitions RENAME TO setting_definitions_gone');

    $this->get('/_errors/broken')
        ->assertStatus(500)
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('status', 500)
            ->has('prefs.locale')
            ->where('brand.name_en', 'Dorodi')
            ->etc());

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'settings could not be read'));
});

// Verifier round 2, LOW 1: a real token failure stops the request inside the web group, before
// SetLocale runs. The notice must still speak the language of the locale cookie, not APP_LOCALE.
it('words the expired-page notice in the cookie language on a real token failure', function (string $appLocale, string $cookie): void {
    Route::middleware('web')->post('/_errors/real-form', fn () => 'saved');
    Route::getRoutes()->refreshNameLookups();
    config(['app.locale' => $appLocale]);
    app()->setLocale($appLocale);
    // Laravel skips the token check while unit tests run; outside "testing" it runs for real.
    app()->detectEnvironment(fn (): string => 'production');

    $expected = trans('feedback.error_page.419.message', [], $cookie);
    expect($expected)->not->toBe(trans('feedback.error_page.419.message', [], $appLocale));

    $this->from('/settings')
        ->withUnencryptedCookie('locale', $cookie)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/_errors/real-form')
        ->assertRedirect('/settings')
        ->assertSessionHas(SessionKey::FLASH_DATA.'.toast', ['type' => 'error', 'message' => $expected]);
})->with([
    'APP_LOCALE bn, cookie en' => ['bn', 'en'],
    'APP_LOCALE en, cookie bn' => ['en', 'bn'],
]);

it('ignores a locale cookie outside the allow-list on a real token failure', function (): void {
    Route::middleware('web')->post('/_errors/real-form', fn () => 'saved');
    Route::getRoutes()->refreshNameLookups();
    config(['app.locale' => 'en']);
    app()->setLocale('en');
    app()->detectEnvironment(fn (): string => 'production');

    $this->from('/settings')
        ->withUnencryptedCookie('locale', 'xx')
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/_errors/real-form')
        ->assertRedirect('/settings')
        // Verifier round 3, LOW 4: the exact fallback. No surface on this route counts as a
        // patient page, whose default language (lang.patient_default) is Bangla.
        ->assertSessionHas(SessionKey::FLASH_DATA.'.toast', [
            'type' => 'error',
            'message' => trans('feedback.error_page.419.message', [], 'bn'),
        ]);

    expect(app()->getLocale())->toBe('bn');
});
