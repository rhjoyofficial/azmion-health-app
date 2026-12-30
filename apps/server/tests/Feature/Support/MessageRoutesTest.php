<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Support\SupportServiceProvider;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

/*
 * The routes of the messages as data (plan-WP-15 "Routes", 15a): who may call each one, its limiter and its middleware, in the order
 * they run. A route that is missing here, or has another guard, is red.
 */

const MESSAGE_OWN = 'can:support.notifications.read_own';

const MESSAGE_APP = ['web', 'auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', MESSAGE_OWN, 'throttle:api'];

const MESSAGE_CONSOLE = ['web', 'auth', 'device-session', 'surface:console', 'idle', 'auth-page', MESSAGE_OWN, 'throttle:api'];

const MESSAGE_ADMIN = ['web', 'auth', 'device-session', 'surface:admin', 'idle', 'auth-page'];

const MESSAGE_API = ['api', 'auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'auth-page', MESSAGE_OWN, 'throttle:api'];

const MESSAGE_PUBLISH = [...MESSAGE_ADMIN, 'can:support.templates.publish', 'throttle:api', 'step_up', Idempotency::class];

const MESSAGE_ROUTES = [
    'GET app/notices' => MESSAGE_APP,
    'POST app/notices/read' => MESSAGE_APP,
    'GET console/notices' => MESSAGE_CONSOLE,
    'POST console/notices/read' => MESSAGE_CONSOLE,
    'GET admin/notices' => [...MESSAGE_ADMIN, MESSAGE_OWN, 'throttle:api'],
    'POST admin/notices/read' => [...MESSAGE_ADMIN, MESSAGE_OWN, 'throttle:api'],
    'GET admin/message-texts' => [...MESSAGE_ADMIN, 'can:support.templates.edit', 'throttle:api'],
    'GET admin/message-texts/{text}' => [...MESSAGE_ADMIN, 'can:support.templates.edit', 'throttle:api'],
    'POST admin/message-texts/{text}' => [...MESSAGE_ADMIN, 'can:support.templates.edit', 'throttle:api', Idempotency::class],
    'POST admin/message-texts/{text}/publish' => MESSAGE_PUBLISH,
    'POST admin/message-texts/{text}/restore' => MESSAGE_PUBLISH,
    'GET admin/message-log' => [...MESSAGE_ADMIN, 'can:support.message_log.read', 'throttle:api'],
    'POST admin/message-log/search' => [...MESSAGE_ADMIN, 'can:support.message_log.read', 'throttle:patient_lookup'],
    'GET api/v1/me/notifications' => MESSAGE_API,
    'POST api/v1/me/notifications/read' => MESSAGE_API,
];

it('guards each route of the messages, and has no other', function (): void {
    $namespace = substr(SupportServiceProvider::class, 0, (int) strrpos(SupportServiceProvider::class, '\\'));
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->getActionName(), $namespace)) {
            $found[implode('', array_diff($route->methods(), ['HEAD'])).' '.$route->uri()] = $route->gatherMiddleware();
        }
    }
    ksort($found);
    $wanted = MESSAGE_ROUTES;
    ksort($wanted);

    expect($found)->toBe($wanted);
});

it('takes an id in an address as an id only, and asks the step-up of the admin side', function (): void {
    $texts = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route): bool => str_contains($route->uri(), '{text}'));

    expect($texts)->toHaveCount(4)->and($texts->every(fn (RoutingRoute $route): bool => isset($route->wheres['text'])))->toBeTrue()
        ->and($texts->filter(fn (RoutingRoute $route): bool => in_array('step_up', $route->gatherMiddleware(), true))->every(fn (RoutingRoute $route): bool => $route->defaults['surface'] === 'admin'))->toBeTrue();
});

it('opens no door for an SMS service before there is one', function (): void {
    // The two that are there belong to the bank (plan-WP-13 decision 11) and to the call server (plan-WP-16 decision 9).
    expect(collect(Route::getRoutes()->getRoutes())->map(fn (RoutingRoute $route): string => $route->uri())->filter(fn (string $uri): bool => str_contains($uri, 'webhooks'))->sort()->values()->all())
        ->toBe(['webhooks/livekit', 'webhooks/sslcommerz/ipn']);
});
