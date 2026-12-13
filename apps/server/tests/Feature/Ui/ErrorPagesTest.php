<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Session\TokenMismatchException;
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
    'not found (outside every route)' => ['/no-such-page', 404],
    'no permission' => ['/_errors/forbidden', 403],
    'server error' => ['/_errors/broken', 500],
    'unavailable' => ['/_errors/down', 503],
]);

it('renders it in the page language', function (): void {
    $this->withUnencryptedCookie('locale', 'bn')
        ->get('/no-such-page')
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

it('leaves JSON errors as JSON', function (): void {
    $this->getJson('/no-such-page')->assertNotFound()->assertJsonStructure(['message']);
    $this->get('/api/v1/no-such-thing')->assertNotFound()->assertJsonStructure(['message']);
});

it('leaves the developer error page alone on a local machine with debug on', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    config(['app.debug' => true]);

    $response = $this->get('/_errors/broken')->assertStatus(500);

    // Laravel's own page, not the Inertia root view.
    expect($response->original)->not->toBeInstanceOf(View::class);
});
