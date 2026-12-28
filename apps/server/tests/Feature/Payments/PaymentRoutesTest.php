<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Payments\PaymentsServiceProvider;
use App\Modules\Payments\Support\MoneyRights;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * The routes of payments as data (plan-WP-13, "Routes"): who may call each one, its limiter and its middleware, in the order they run. A
 * route that is missing here, or has another guard, is red.
 */

const PAY_PATIENT = ['web', 'auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'];

const PAY_ADMIN = ['web', 'auth', 'device-session', 'surface:admin', 'idle', 'auth-page'];

const PAY_APP = ['api', 'auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page'];

const PAY_PATIENT_ROUTES = [
    'GET app/people/{person}/bookings/{booking}/pay' => ['can:payments.checkout.pay', 'throttle:api', 'person:bookings', 'person:payments'],
    'POST app/people/{person}/bookings/{booking}/pay' => ['can:payments.checkout.pay', 'throttle:booking_write', 'person:bookings', 'person:payments'],
    'GET app/payments' => ['can:payments.payments.read_own', 'throttle:api'],
    'GET app/payments/{checkout}' => ['can:payments.payments.read_own', 'throttle:api'],
    // Never `booking_write`: whoever has used up that hour can still stop.
    'POST app/payments/{checkout}/stop' => ['can:payments.checkout.pay', 'throttle:api'],
    'POST app/payments/{checkout}/refund-request' => ['can:payments.refunds.request', 'throttle:booking_write'],
    'GET app/payments/{payment}/wait' => ['can:payments.checkout.pay', 'throttle:api'],
    'GET app/payments/{payment}/state' => ['can:payments.checkout.pay', 'throttle:api'],
    'GET app/payments/papers/{invoice}' => ['signed', 'can:payments.payments.read_own', 'throttle:api'],
    'POST app/refunds/{refund}/to-wallet' => ['can:payments.refunds.request', 'throttle:api'],
    'GET practice-bank/{payment}' => ['can:payments.checkout.pay', 'throttle:api'],
    'POST practice-bank/{payment}' => ['can:payments.checkout.pay', 'throttle:api'],
];

const PAY_ADMIN_ROUTES = [
    'GET admin/money' => ['can:payments.ledger.read', 'throttle:api'],
    'GET admin/money/payments' => ['can:payments.ledger.read', 'throttle:api'],
    'GET admin/money/payments/{payment}' => ['can:payments.ledger.read', 'throttle:api'],
    'POST admin/money/payments/{payment}/release' => ['can:payments.held_payments.decide', 'step_up', 'throttle:api'],
    'POST admin/money/payments/{payment}/refuse' => ['can:payments.held_payments.decide', 'step_up', 'throttle:api'],
    'GET admin/money/refunds' => ['can:payments.refunds.issue', 'throttle:api'],
    'POST admin/money/refunds' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    'POST admin/money/refunds/{refund}/approve' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    'POST admin/money/refunds/{refund}/refuse' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    'POST admin/money/refunds/{refund}/again' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    'POST admin/money/refunds/{refund}/to-wallet' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    'POST admin/money/refunds/{refund}/panel' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    'POST admin/money/checkouts/{checkout}/refund-request' => ['can:payments.refunds.request', 'throttle:api'],
    'POST admin/money/refund-requests/{request}/answer' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    'GET admin/money/papers' => ['can:payments.ledger.read', 'throttle:api'],
    'GET admin/money/papers/{invoice}' => ['signed', 'can:payments.ledger.read', 'throttle:api'],
];

const PAY_APP_ROUTES = [
    'GET api/v1/bookings/{booking}/pay' => ['can:payments.checkout.pay', 'throttle:api'],
    'POST api/v1/bookings/{booking}/pay' => ['can:payments.checkout.pay', 'throttle:booking_write', Idempotency::class],
    'GET api/v1/payments/{payment}' => ['can:payments.checkout.pay', 'throttle:api'],
    'GET api/v1/me/payments' => ['can:payments.payments.read_own', 'throttle:api'],
    'GET api/v1/me/payments/{checkout}' => ['can:payments.payments.read_own', 'throttle:api'],
    'POST api/v1/me/payments/{checkout}/stop' => ['can:payments.checkout.pay', 'throttle:api', Idempotency::class],
    'POST api/v1/me/payments/{checkout}/refund-requests' => ['can:payments.refunds.request', 'throttle:booking_write', Idempotency::class],
    'GET api/v1/me/papers/{invoice}' => ['can:payments.payments.read_own', 'throttle:api'],
    'POST api/v1/me/refunds/{refund}/to-wallet' => ['can:payments.refunds.request', 'throttle:api', Idempotency::class],
];

/** Nobody is signed in here: no session, no form token. The only two. */
const PAY_BANK_ROUTES = [
    'POST webhooks/sslcommerz/ipn' => ['throttle:webhooks'],
    'GET|POST payments/sslcommerz/return/{result}' => ['throttle:public'],
];

/** Written in step 1; every other one answers 404 until its group fills the controller, and then its line comes here. */
const PAY_WRITTEN = [
    'POST app/people/{person}/bookings/{booking}/pay', 'POST app/payments/{checkout}/stop', 'GET practice-bank/{payment}', 'POST practice-bank/{payment}',
    'POST api/v1/bookings/{booking}/pay', 'POST api/v1/me/payments/{checkout}/stop',
    // The finance pages (group C).
    'GET admin/money', 'GET admin/money/payments', 'GET admin/money/payments/{payment}', 'POST admin/money/payments/{payment}/release', 'POST admin/money/payments/{payment}/refuse',
    'GET admin/money/refunds', 'POST admin/money/refunds', 'POST admin/money/refunds/{refund}/approve', 'POST admin/money/refunds/{refund}/refuse', 'POST admin/money/refunds/{refund}/again',
    'POST admin/money/refunds/{refund}/to-wallet', 'POST admin/money/refunds/{refund}/panel', 'POST admin/money/checkouts/{checkout}/refund-request', 'POST admin/money/refund-requests/{request}/answer',
    'POST admin/money/approvals/{approval}/approve', 'POST admin/money/approvals/{approval}/refuse',
    'GET app/people/{person}/bookings/{booking}/pay', 'GET app/payments', 'GET app/payments/{checkout}', 'GET app/payments/{payment}/wait', 'GET app/payments/{payment}/state',
    'POST app/payments/{checkout}/refund-request',
    'GET api/v1/bookings/{booking}/pay', 'GET api/v1/payments/{payment}', 'GET api/v1/me/payments', 'GET api/v1/me/payments/{checkout}',
    'POST api/v1/me/payments/{checkout}/refund-requests',
    'POST webhooks/sslcommerz/ipn', 'GET|POST payments/sslcommerz/return/{result}',
    // Group D: the papers.
    'GET app/payments/papers/{invoice}', 'GET admin/money/papers', 'GET admin/money/papers/{invoice}', 'GET api/v1/me/papers/{invoice}',
];

/** @return array<string, array<int, string>> */
function pay13_wanted(): array
{
    // Each kind of request has its own right: the route asks for one of them, TwoPeople for the one of the row.
    $anyOf = 'can_any:'.implode(',', array_values(array_unique(MoneyRights::OF_KIND)));
    $approvals = array_fill_keys(['POST admin/money/approvals/{approval}/approve', 'POST admin/money/approvals/{approval}/refuse'], [$anyOf, 'step_up', 'throttle:api']);
    $with = static fn (array $before, array $routes): array => array_map(static fn (array $own): array => [...$before, ...$own], $routes);
    $all = [...$with(PAY_PATIENT, PAY_PATIENT_ROUTES), ...$with(PAY_ADMIN, [...PAY_ADMIN_ROUTES, ...$approvals]), ...$with(PAY_APP, PAY_APP_ROUTES), ...PAY_BANK_ROUTES];
    ksort($all);

    return $all;
}

/** @return array<string, RoutingRoute> all of the module but the fees of WP-11 */
function pay13_routes(): array
{
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->getActionName(), 'App\Modules\Payments\\') && ! str_contains($route->getActionName(), 'Fee')) {
            $found[implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri()] = $route;
        }
    }
    ksort($found);

    return $found;
}

it('has exactly these routes, each with its key, its limiter and its middleware in this order', function (): void {
    expect(array_map(static fn (RoutingRoute $route): array => $route->gatherMiddleware(), pay13_routes()))->toBe(pay13_wanted());
});

it('has the address of the practice bank only on a computer of ours', function (string $environment, bool $isThere): void {
    app()->detectEnvironment(static fn (): string => $environment);
    Route::setRoutes(new RouteCollection);
    (new PaymentsServiceProvider(app()))->boot();
    $found = pay13_routes();

    expect(array_key_exists('GET practice-bank/{payment}', $found))->toBe($isThere)->and(array_key_exists('POST practice-bank/{payment}', $found))->toBe($isThere)
        ->and($found)->toHaveKey('GET app/payments');
})->with([['testing', true], ['local', true], ['staging', false], ['production', false]]);

it('takes ids only where an address holds one, and the three answers of the bank', function (): void {
    foreach (pay13_routes() as $address => $route) {
        expect($route->getName())->not->toBeNull($address);
        foreach ($route->parameterNames() as $name) {
            $rule = '/^('.($route->wheres[$name] ?? '.*').')$/';
            expect(preg_match($rule, $name === 'result' ? 'success' : '0194b3a0-0000-7000-8000-0000000000aa'))->toBe(1, "{$address} {$name}")
                ->and(preg_match($rule, 'index.php'))->toBe(0, "{$address} {$name}");
        }
    }
});

it('says 404 where the part of a group is not built yet', function (): void {
    foreach (array_diff_key(pay13_routes(), array_flip(PAY_WRITTEN)) as $address => $route) {
        $ids = array_map(static fn (): string => (string) Str::uuid7(), array_flip($route->parameterNames()));
        try {
            app()->call([app((string) $route->getControllerClass()), $route->getActionMethod()], $ids);
            $answer = 'an answer';
        } catch (NotFoundHttpException) {
            $answer = '404';
        }
        expect($answer)->toBe('404', $address);
    }
});
