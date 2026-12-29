<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FlowsFixtures;

// A signed-in person who opens an address of another area met raw JSON (EnsureSurface). A person gets a page with words and a
// way home; a program, a list that asks for its rows and a write keep the problem answer they can read.

beforeEach(function (): void {
    FlowsFixtures::boot();
});

/**
 * A visit as the client of Inertia sends it.
 *
 * @param  array<string, string>  $more
 * @return array<string, string>
 */
function wrongSurfaceVisit(array $more = []): array
{
    return ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), ...$more];
}

it('shows a page with words and the way to the own home', function (array $roles, string $own, string $url, string $locale): void {
    $user = $roles === ['PAT'] ? FlowsFixtures::patient() : FlowsFixtures::login($roles);
    FlowsFixtures::webSignIn($user, $own)->assertRedirect('/'.$own);

    $this->withUnencryptedCookie('locale', $locale)->get($url)->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('status', 403)
            ->where('wrongArea.title', trans('auth_errors.wrong_area.title', locale: $locale))
            ->where('wrongArea.message', trans('auth_errors.wrong_area.message', locale: $locale))
            ->where('wrongArea.homeUrl', '/'.$own)
            ->where('prefs.locale', $locale)
            ->etc());

    expect(trans('auth_errors.wrong_area.title', locale: $locale))->not->toStartWith('auth_errors')
        ->and(trans('auth_errors.wrong_area.message', locale: $locale))->not->toStartWith('auth_errors');
    // Nobody is signed out by an address.
    expect(auth()->id())->toBe($user->id);
})->with([
    'a patient at the admin panel' => [['PAT'], 'app', '/admin', 'en'],
    'a patient at the console, in Bangla' => [['PAT'], 'app', '/console', 'bn'],
    'a staff member at the patient pages' => [['OPS'], 'admin', '/app', 'en'],
]);

it('shows it to a link inside the app too', function (): void {
    FlowsFixtures::webSignIn(FlowsFixtures::patient(), 'app');

    $this->get('/admin', wrongSurfaceVisit())->assertForbidden()->assertHeader('X-Inertia', 'true')->assertJsonPath('component', 'error');
});

it('keeps the problem answer for whoever is no reader of a page', function (Closure $headers): void {
    FlowsFixtures::webSignIn(FlowsFixtures::patient(), 'app');

    $this->get('/admin', $headers())->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'wrong_surface');
})->with([
    'a program' => [fn (): array => ['Accept' => 'application/json']],
    'a list that asks for its rows' => [fn (): array => wrongSurfaceVisit(['X-Inertia-Partial-Data' => 'rows', 'X-Inertia-Partial-Component' => 'admin/home'])],
]);

it('keeps the problem answer for a write', function (): void {
    FlowsFixtures::webSignIn(FlowsFixtures::patient(), 'app');

    $this->post('/admin/active-role', [], wrongSurfaceVisit())
        ->assertForbidden()->assertJsonPath('code', 'wrong_surface');
});
