<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
 * plan-WP-08: the Accounts routes as data. Step 1 builds the `if-match` middleware (decision 8: a missing or empty
 * If-Match on the three versioned API writes answers 428 precondition_required before the controller runs); the route
 * table (who may call each route, its limiter, its middleware) is added here as the groups build the routes.
 */

/**
 * The routes that carry `if-match` (decision 8): the two profile PATCHes and the sharing PUT; and of WP-12 the move and the
 * cancel of a booking and its form, which say 412 to an old version too.
 */
const ACCOUNTS_IF_MATCH_ROUTES = [
    'PATCH api/v1/me/profile', 'PATCH api/v1/profiles/{person}', 'POST api/v1/bookings/{booking}/cancel', 'POST api/v1/bookings/{booking}/reschedule',
    'PUT api/v1/bookings/{booking}/intake', 'PUT api/v1/profiles/{person}/sharing',
];

/**
 * Group B (decisions 17, 18, 20, 46): who may call each route, its limiter, the person's scope and the step-up, in the
 * order they run after the sign-in checks. RouteCoverageTest asks for some `can:`; this names which one.
 */
const ACCOUNTS_ACCESS_ROUTES = [
    'GET /sharing' => ['can:accounts.caregivers.link', 'throttle:api', 'person:manage'],
    'PUT /sharing' => ['can:accounts.caregivers.link', 'throttle:api', 'person:manage'],
    'POST /hidden-items' => ['can:accounts.caregivers.link', 'throttle:api', 'person:manage'],
    'DELETE /hidden-items/{rule}' => ['can:accounts.caregivers.link', 'throttle:api', 'person:manage', 'step_up'],
    'GET /access-log' => ['can:foundation.access_log.read_own', 'throttle:api', 'person:manage'],
];

beforeEach(function (): void {
    Route::put('/api/v1/_test/if-match', fn () => response()->json(['ran' => true]))->middleware('if-match');
});

it('answers 428 precondition_required, before the controller runs, when If-Match is missing or empty (decision 8)', function (?string $header): void {
    $headers = ['Accept-Language' => 'en'];
    if ($header !== null) {
        $headers['If-Match'] = $header;
    }

    $answer = $this->putJson('/api/v1/_test/if-match', [], $headers);

    $answer->assertStatus(428)->assertHeader('Content-Type', 'application/problem+json');
    expect($answer->json('code'))->toBe('precondition_required')
        ->and($answer->json('title'))->toBe(__('accounts_errors.precondition_required', [], 'en'))
        ->and($answer->json('title'))->not->toBe('precondition_required')
        ->and($answer->json('ran'))->toBeNull();
})->with(['missing' => [null], 'empty' => [''], 'spaces' => ['   ']]);

it('speaks Bangla by default', function (): void {
    $answer = $this->putJson('/api/v1/_test/if-match', [], ['Accept-Language' => 'bn'])->assertStatus(428);

    expect($answer->json('title'))->toBe(__('accounts_errors.precondition_required', [], 'bn'))
        ->and($answer->json('title'))->not->toBe(__('accounts_errors.precondition_required', [], 'en'));
});

it('lets the request through when If-Match carries a version; the version check itself is the Action\'s (ETag)', function (): void {
    $this->putJson('/api/v1/_test/if-match', [], ['If-Match' => '"v1"'])->assertOk()->assertJson(['ran' => true]);
});

it('puts if-match on exactly the versioned API writes and on no other route', function (): void {
    $carrying = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => in_array('if-match', $route->gatherMiddleware(), true))
        ->map(fn (RoutingRoute $route): string => implode('|', $route->methods()).' '.$route->uri())
        // The two versioned writes of the vault are held by tests/Feature/Vault/VaultRoutesTest.php (plan-WP-18 decision 18).
        ->reject(fn (string $route): bool => str_contains($route, '_test/') || str_ends_with($route, '/vault-items/{item}'))
        ->sort()->values()->all();

    expect($carrying)->toBe(ACCOUNTS_IF_MATCH_ROUTES);
});

it('guards each route of sharing, hidden items and the access log with its own permission, limiter, scope and step-up', function (string $route, array $guards): void {
    [$method, $path] = explode(' ', $route);
    $uris = $path === '/access-log'
        ? ['app/account/access-log', 'api/v1/me/access-log', 'api/v1/profiles/{person}/access-log']
        : ["app/people/{person}{$path}", "api/v1/profiles/{person}{$path}"];
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $candidate) {
        if (in_array($method, $candidate->methods(), true) && in_array($candidate->uri(), $uris, true)) {
            $found[$candidate->uri()] = array_values(array_filter($candidate->gatherMiddleware(), fn (string $guard): bool => preg_match('/^(can:|throttle:|person:|step_up$)/', $guard) === 1));
        }
    }

    ksort($found);
    sort($uris);
    expect($found)->toBe(array_fill_keys($uris, $guards));
})->with(array_map(fn (string $route): array => [$route, ACCOUNTS_ACCESS_ROUTES[$route]], array_combine(array_keys(ACCOUNTS_ACCESS_ROUTES), array_keys(ACCOUNTS_ACCESS_ROUTES))));
