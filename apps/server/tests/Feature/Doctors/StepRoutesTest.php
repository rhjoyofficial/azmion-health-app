<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
 * The routes of the doctors and of their fees as one list (plan-WP-11, "Routes", the word STEP, and Proof "a walk of the STEP
 * routes"): a new write that forgets the PIN, or one that drops it, is seen here. That each refuses without a fresh PIN:
 * ReviewRoutesTest, FeeRoutesTest, DutyRolesTest.
 */

const WP11W12_STEP_ROUTES = [
    'POST admin/doctor-applications/{doctor}/decision', 'PUT admin/doctor-applications/{doctor}/retention',
    'PATCH admin/doctors/{doctor}/status', 'POST admin/doctors/{doctor}/bmdc',
    'POST admin/doctors/{doctor}/credentials/{credential}/decision', 'PATCH admin/doctors/{doctor}/credentials/{credential}/dates',
    'POST admin/doctors/{doctor}/fees', 'DELETE admin/doctors/{doctor}/fees/{fee}',
    'POST admin/specialities/{speciality}/fees', 'DELETE admin/specialities/{speciality}/fees/{fee}',
    'POST admin/doctors/{doctor}/fee-offers', 'POST admin/doctors/{doctor}/fee-offers/{offer}/answer', 'DELETE admin/doctors/{doctor}/fee-offers/{offer}',
    'PUT admin/doctors/{doctor}/duty-roles', 'POST admin/doctors/{doctor}/second-step/reset', 'POST admin/doctors/{doctor}/phone', 'POST admin/doctors/{doctor}/unlock',
    'POST admin/doctor-document-types', 'PATCH admin/doctor-document-types/{type}',
    // The money (plan-WP-13): held payments, refunds and the second person. Their keys and limits stand in PaymentRoutesTest.
    'POST admin/money/payments/{payment}/release', 'POST admin/money/payments/{payment}/refuse',
    'POST admin/money/refunds', 'POST admin/money/refunds/{refund}/approve', 'POST admin/money/refunds/{refund}/refuse', 'POST admin/money/refunds/{refund}/again',
    'POST admin/money/refunds/{refund}/to-wallet', 'POST admin/money/refunds/{refund}/panel', 'POST admin/money/refund-requests/{request}/answer',
    'POST admin/money/approvals/{approval}/approve', 'POST admin/money/approvals/{approval}/refuse',
    // Wallets and what is still to pay (WP-13b).
    'POST app/wallet/payouts', 'POST admin/money/dues/{due}/waive', 'POST admin/money/wallets/{user}/adjust', 'POST admin/money/wallet-payouts/{payout}/ask',
    'POST admin/money/wallet-payouts/{payout}/refuse', 'POST admin/money/wallet-payouts/{payout}/paid', 'POST admin/money/wallet-payouts/{payout}/panel',
    'POST admin/money/wallet-payouts/{payout}/account',
    // The money of doctors (WP-13c): the wish of the doctor, the batches, the bank, holds, and doctors who have left.
    'POST console/earnings/withdrawals', 'POST console/earnings/withdrawals/{withdrawal}/cancel', 'PUT console/earnings/account', 'POST api/v1/doctor/me/withdrawals',
    'POST admin/money/withdrawals/{withdrawal}/decide', 'POST admin/money/payout-holds/{doctor}', 'POST admin/money/payout-holds/{doctor}/lift',
    'POST admin/money/batches', 'POST admin/money/batches/{run}/approve', 'POST admin/money/batches/{run}/cancel', 'POST admin/money/batches/{run}/bank-list/{format}',
    'POST admin/money/batches/{run}/items/{item}/paid', 'POST admin/money/batches/{run}/items/{item}/failed', 'POST admin/money/batches/{run}/items/{item}/returned',
    'POST admin/money/batches/{run}/items/{item}/account', 'POST admin/money/bank-files', 'POST admin/money/differences/{difference}/solve',
    'POST admin/money/last-payouts/{doctor}', 'POST admin/money/left-doctors/{doctor}/account', 'POST admin/money/left-shares/{earning}',
    'POST admin/money/approvals/{approval}/account',
    // The recordings of calls (plan-WP-16 decisions 36 and 37): the rules, and the two people who open an older film for its patient.
    'POST admin/recording-rules', 'DELETE admin/recording-rules/{rule}',
    'POST admin/recording-requests/{recordingRequest}/decide', 'POST admin/recording-requests/{recordingRequest}/deliver',
];

/** @return array<string, RoutingRoute> "METHOD uri" => the route, those of the Doctors and the Payments module and of the office for recordings */
function wp11w12_routes(): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (preg_match('/^App\\\\Modules\\\\((Doctors|Payments)\\\\|.*\\\\Recording(Rule|Request)Controller@)/', $route->getActionName()) === 1) {
            $method = collect($route->methods())->first(fn (string $method): bool => $method !== 'HEAD');
            $routes["{$method} {$route->uri()}"] = $route;
        }
    }

    return $routes;
}

it('asks for the PIN again on exactly the routes the plan marks', function (): void {
    $routes = wp11w12_routes();
    $found = array_keys(array_filter($routes, fn (RoutingRoute $route): bool => in_array('step_up', $route->gatherMiddleware(), true)));

    expect(count($routes))->toBeGreaterThan(70)->and($found)->toEqualCanonicalizing(WP11W12_STEP_ROUTES);
});

it('asks who it is before the key, and the key before the PIN', function (): void {
    foreach (wp11w12_routes() as $name => $route) {
        // As the router runs them, after its own sorting by priority.
        $order = array_values(array_map(fn (mixed $one): string => is_string($one) ? $one : $one::class, app('router')->gatherRouteMiddleware($route)));
        $at = function (string $what) use ($order): ?int {
            foreach ($order as $place => $class) {
                if (str_contains($class, $what)) {
                    return $place;
                }
            }

            return null;
        };
        $key = $at('Auth\\Middleware\\Authorize') ?? $at('Middleware\\CanAny');
        if ($key === null) {
            continue; // the guest routes, each on the public list of RouteCoverageTest
        }
        expect($at('Auth\\Middleware\\Authenticate'))->not->toBeNull($name)->toBeLessThan($key, $name);
        if (in_array($name, WP11W12_STEP_ROUTES, true)) {
            expect($at('RequireFreshStepUp'))->not->toBeNull($name)->toBeGreaterThan($key, $name);
        }
    }
});

it('serves the photo of a doctor with its own limit, outside the web group', function (): void {
    foreach (['doctors.photo', 'doctors.photo.small'] as $name) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain('throttle:media')->not->toContain('throttle:public')->not->toContain('web');
    }
});
