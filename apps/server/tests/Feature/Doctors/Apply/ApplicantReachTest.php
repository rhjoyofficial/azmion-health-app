<?php

declare(strict_types=1);

use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * How far a login without a role gets (plan-WP-11 decision 4, the walk over all routes): every page of the console and of
 * the admin panel behind a sign-in answers 403 or 404 to an applicant, except the block of the own application and the own
 * fee offers, which an applicant may make (decision 30). A route that a later group adds without its key fails here.
 */

const WP11A_OPEN = [
    'console/application', 'console/application/profile', 'console/application/qualifications', 'console/application/specialities',
    'console/application/photo', 'console/application/credentials', 'console/application/submit', 'console/application/withdraw',
    'console/fee-offers',
];

/** The own account of any login, built by WP-07: the second step, the devices, the phone, leaving, the sign-in itself. */
const WP11A_ACCOUNT = ['console/account', 'console/logout', 'console/security', 'console/two-step', 'console/devices', 'console/step-up', 'console/login', 'console/pin'];

/** The own devices and the own PIN, open to an applicant since the browser walk (N13): ApplicantSecurityTest. */
const WP11A_OWN_LOGIN = ['console/settings/security', 'console/settings/devices', 'console/settings/pin'];

beforeEach(function (): void {
    ApplyFixtures::boot();
});

it('stops an applicant on every other route of the console and of the admin panel', function (): void {
    $user = ApplyFixtures::signIn(ApplyFixtures::applicant());
    $opened = [];
    $walked = 0;
    foreach (Route::getRoutes() as $route) {
        /** @var LaravelRoute $route */
        $uri = $route->uri();
        $isPanel = Str::startsWith($uri, ['console', 'admin']);
        if (! $isPanel || ! in_array('auth', $route->gatherMiddleware(), true) || in_array($uri, WP11A_OPEN, true)) {
            continue;
        }
        $walked++;
        // Every call of this walk comes from one login within one second; the limits have their own tests.
        Cache::flush();
        $method = $route->methods()[0];
        $url = '/'.preg_replace('/\{[^}]+\}/', (string) Str::uuid7(), $uri);
        $this->actingAs($user)->withSession(session()->all());
        $status = $this->withHeaders(SettingsFixtures::inertia(url('/console/application')))->call($method, $url)->getStatusCode();
        if (! in_array($status, [403, 404], true)) {
            $opened["{$method} {$uri}"] = $status;
        }
    }
    $strange = array_filter($opened, fn (string $door): bool => ! Str::contains($door, [...WP11A_ACCOUNT, ...WP11A_OWN_LOGIN]), ARRAY_FILTER_USE_KEY);

    // The start page sends an applicant to the own application and shows nothing.
    expect($walked)->toBeGreaterThan(40)->and($strange)->toBe(['GET console' => 302]);
    ApplyFixtures::signIn($user);
    ApplyFixtures::page('/console')->assertRedirect('/console/application');
});

it('opens the application block to its owner only', function (Closure $make, int $status): void {
    ApplyFixtures::signIn($make());

    ApplyFixtures::page('/console/application')->assertStatus($status);
    ApplyFixtures::send('PUT', '/console/application/profile')->assertStatus($status === 200 ? 303 : $status);
    ApplyFixtures::send('POST', '/console/application/credentials')->assertStatus($status === 200 ? 303 : $status);
    ApplyFixtures::submit()->assertStatus($status === 200 ? 303 : $status);
})->with([
    'an applicant' => [fn () => ApplyFixtures::applicant(), 200],
    'a doctor login without an application' => [fn () => FactorsFixtures::user([], kind: 'doctor'), 404],
]);

it('asks for a sign-in, and is closed to a patient and to staff', function (): void {
    $this->get('/console/application')->assertRedirect();
    foreach (['PAT', 'ML', 'ADM'] as $role) {
        ApplyFixtures::signIn(FactorsFixtures::user([$role]), $role === 'PAT' ? Surface::PatientWeb : Surface::Admin);

        ApplyFixtures::page('/console/application')->assertForbidden();
    }
});

it('never answers a page that a browser or a proxy keeps', function (): void {
    ApplyFixtures::signIn(ApplyFixtures::applicant());
    expect(ApplyFixtures::page('/console/application')->assertOk()->headers->get('Cache-Control'))->toContain('no-store');

    ApplyFixtures::signIn(ApplyFixtures::doctor());
    foreach (['/console/application', '/console/credentials', '/console/profile', '/console/consent/doctor'] as $url) {
        expect(ApplyFixtures::page($url)->assertOk()->headers->get('Cache-Control'))->toContain('no-store');
    }
});
