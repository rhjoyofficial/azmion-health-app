<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Support\SupportServiceProvider;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

/*
 * The routes of the module as data (plan-WP-15 "Routes", 15a and 15b): who may call each one, its limiter and its middleware, in the order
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

/**
 * The routes of the conversations, the complaints and the contact page (plan-WP-15 "Routes", 15b), as one line each: what they may
 * do, and what stands at the door after the login and its surface.
 *
 * @return array<string, list<string>>
 */
function wp15bWantedRoutes(): array
{
    $own = 'can:support.chat.use';
    $file = 'can:support.complaints.file';
    $write = ['throttle:support_write', Idempotency::class];
    $routes = [];
    // The own side: conversations and complaints, on the website, in the console and in the phone app.
    foreach (['app' => MESSAGE_APP, 'console' => MESSAGE_CONSOLE, 'api/v1' => MESSAGE_API] as $area => $door) {
        $door = array_slice($door, 0, -2);
        $talk = $area === 'api/v1' ? ['GET support/threads', 'POST support/threads', 'POST support/threads/{thread}/messages', 'POST support/callback-requests']
            : ['GET support', 'POST support/messages', 'POST support/call-backs'];
        $cases = ['GET complaints', 'GET complaints/{complaint}', 'POST complaints', 'POST complaints/{complaint}/messages', 'POST complaints/{complaint}/accept', 'POST complaints/{complaint}/reopen'];
        foreach ([$own => $talk, $file => $cases] as $right => $lines) {
            foreach ($lines as $line) {
                [$method, $path] = explode(' ', $line);
                $routes["{$method} {$area}/{$path}"] = [...$door, $right, ...($method === 'GET' ? ['throttle:api'] : $write)];
            }
        }
    }
    // What is written down is written once (Idempotency); a number is shown a few times an hour (support_number).
    $once = [Idempotency::class];
    $number = ['throttle:support_number'];
    $desk = function (string $address, array $door, array $steps) use (&$routes): void {
        foreach ($steps as $line => $more) {
            [$method, $path] = explode(' ', $line);
            $routes[rtrim("{$method} {$address}/{$path}", '/')] = [...$door, ...$more];
        }
    };
    $complaint = ['GET ' => [], 'GET {complaint}' => [], 'POST {complaint}/take' => [], 'POST {complaint}/seen' => [], 'POST {complaint}/topic' => [], 'POST {complaint}/visit' => [],
        'POST {complaint}/clinical' => [], 'POST {complaint}/number' => $number, 'POST {complaint}/notes' => $once, 'POST {complaint}/reply' => $once,
        'POST {complaint}/ask-doctor' => $once, 'POST {complaint}/resolve' => $once, 'POST {complaint}/escalate' => $once];
    $handle = ['can:support.complaints.handle', 'throttle:api'];
    $desk('admin/complaints', [...MESSAGE_ADMIN, ...$handle], [...$complaint, 'GET list' => []]);
    $desk('console/shift-complaints', [...array_slice(MESSAGE_CONSOLE, 0, -2), ...$handle], $complaint);
    // The doctor who is asked: nothing but the question.
    $desk('console/questions', [...array_slice(MESSAGE_CONSOLE, 0, -2), 'can:support.complaints.answer_own'], ['GET ' => ['throttle:api'], 'GET {statement}' => ['throttle:api'], 'POST {statement}/answer' => $write]);
    $admin = [...MESSAGE_ADMIN, 'throttle:api'];
    $desk('admin/support', [...$admin, 'can:support.chat.answer'], ['GET ' => [], 'GET threads/{thread}' => [], 'POST threads/{thread}/take' => [], 'POST threads/{thread}/messages' => $once,
        'POST threads/{thread}/close' => [], 'POST threads/{thread}/seen' => [], 'POST threads/{thread}/number' => $number]);
    $desk('admin/support/tasks', [...$admin, 'can:support.call_tasks.work'], ['GET ' => [], 'POST {task}/take' => [], 'POST {task}/number' => $number, 'POST {task}/outcome' => []]);
    $desk('admin/support/contact', [...$admin, 'can_any:support.chat.answer,support.complaints.handle'], ['GET ' => [], 'GET {message}' => [], 'POST {message}/take' => [], 'POST {message}/seen' => [],
        'POST {message}/hand-over' => [], 'POST {message}/number' => $number, 'POST {message}/complaint' => $once, 'POST {message}/done' => $once, 'POST {message}/spam' => $once]);
    $desk('admin/support/alarm-phones', [...$admin, 'can:settings.edit'], ['GET ' => [], 'POST ' => ['step_up'], 'POST confirm' => ['step_up'], 'DELETE {place}' => ['step_up']]);
    // Reviews (15c): the patient's side on the website and in the app, the doctor's own note, our people, and the public number.
    $rate = 'can:support.ratings.give';
    $desk('app/consults/{consult}/review', [...array_slice(MESSAGE_APP, 0, -2), $rate], ['GET ' => ['throttle:api'], 'POST ' => $write, 'DELETE ' => ['throttle:support_write']]);
    $appDoor = array_replace(array_slice(MESSAGE_API, 0, -2), [3 => CheckForAnyAbility::class.':app:patient']);
    $desk('api/v1/consults/{consult}/reviews', [...$appDoor, $rate], ['GET ' => ['throttle:api'], 'POST ' => $write, 'DELETE ' => ['throttle:support_write']]);
    $routes['POST console/consults/{consult}/feedback'] = [...array_slice(MESSAGE_CONSOLE, 0, -2), $rate, ...$write];
    $routes['GET admin/consult-notes'] = [...MESSAGE_ADMIN, ...$handle];
    $desk('admin/reviews', [...MESSAGE_ADMIN, 'can:support.reviews.moderate', 'throttle:api'], ['GET ' => [], 'POST {review}/publish' => [], 'POST {review}/publish-stars' => [],
        'POST {review}/refuse' => [], 'POST {review}/take-down' => []]);
    $routes['GET api/v1/doctors/{id}/reviews'] = ['api', 'throttle:public'];
    // The emergency numbers, for everybody (WP-05).
    $routes['GET api/v1/emergency-info'] = ['api', 'cache.headers:public;max_age=3600;stale_if_error=604800;etag', 'throttle:public'];

    return $routes;
}

it('guards each route of the messages, of the conversations and of the complaints, and has no other', function (): void {
    $namespace = substr(SupportServiceProvider::class, 0, (int) strrpos(SupportServiceProvider::class, '\\'));
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->getActionName(), $namespace)) {
            $found[implode('', array_diff($route->methods(), ['HEAD'])).' '.$route->uri()] = $route->gatherMiddleware();
        }
    }
    ksort($found);
    $wanted = [...MESSAGE_ROUTES, ...wp15bWantedRoutes()];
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
