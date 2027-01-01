<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Booking\Http\Middleware\InOpenSession;
use App\Modules\Payments\PaymentsServiceProvider;
use App\Modules\Payments\Support\MoneyRights;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

/*
 * The routes of payments as data (plan-WP-13, "Routes"): who may call each one, its limiter and its middleware, in the order they run. A
 * route that is missing here, or has another guard, is red.
 */

const PAY_PATIENT = ['web', 'auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'];

const PAY_ADMIN = ['web', 'auth', 'device-session', 'surface:admin', 'idle', 'auth-page'];

const PAY_CONSOLE = ['web', 'auth', 'device-session', 'surface:console', 'idle', 'auth-page'];

const PAY_DOCTOR_APP = ['api', 'auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor', 'consent-current', 'auth-page', 'can:payments.withdrawals.request'];

const PAY_APP = ['api', 'auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page'];

const PAY_PATIENT_ROUTES = [
    'GET app/people/{person}/bookings/{booking}/pay' => ['can:payments.checkout.pay', 'throttle:api', 'person:bookings', 'person:payments'],
    // WP-14a: the price with a code or tokens, before anything is kept.
    'POST app/people/{person}/bookings/{booking}/pay/quote' => ['can:payments.checkout.pay', 'can:perks.rewards.use', 'throttle:api', 'person:bookings', 'person:payments'],
    'POST app/people/{person}/bookings/{booking}/pay' => ['can:payments.checkout.pay', 'throttle:booking_write', 'person:bookings', 'person:payments'],
    // An order at a partner (WP-22).
    'GET app/people/{person}/orders/{order}/pay' => ['can:payments.checkout.pay', 'throttle:api', 'person:bookings', 'person:payments'],
    'POST app/people/{person}/orders/{order}/pay' => ['can:payments.checkout.pay', 'throttle:booking_write', 'person:bookings', 'person:payments'],
    // A talk for a doctor on duty (WP-21): the leave to act in the place of the bookings.
    'GET app/people/{person}/doctor-chats/{chat}/pay' => ['can:payments.checkout.pay', 'throttle:api', 'person:act_for', 'person:payments'],
    'POST app/people/{person}/doctor-chats/{chat}/pay/quote' => ['can:payments.checkout.pay', 'can:perks.rewards.use', 'throttle:api', 'person:act_for', 'person:payments'],
    'POST app/people/{person}/doctor-chats/{chat}/pay' => ['can:payments.checkout.pay', 'throttle:booking_write', 'person:act_for', 'person:payments'],
    'GET app/payments' => ['can:payments.payments.read_own', 'throttle:api'],
    'GET app/payments/{checkout}' => ['can:payments.payments.read_own', 'throttle:api'],
    // Never `booking_write`: whoever has used up that hour can still stop.
    'POST app/payments/{checkout}/stop' => ['can:payments.checkout.pay', 'throttle:api'],
    'POST app/payments/{checkout}/refund-request' => ['can:payments.refunds.request', 'throttle:booking_write'],
    'GET app/payments/{payment}/wait' => ['can:payments.checkout.pay', 'throttle:api'],
    'GET app/payments/{payment}/state' => ['can:payments.checkout.pay', 'throttle:api'],
    'GET app/payments/papers/{invoice}' => ['signed', 'can:payments.payments.read_own', 'throttle:api'],
    'POST app/refunds/{refund}/to-wallet' => ['can:payments.refunds.request', 'throttle:api'],
    'GET app/wallet' => ['can:payments.payments.read_own', 'throttle:api'],
    'POST app/wallet/payouts' => ['can:payments.refunds.request', 'step_up', 'throttle:booking_write'],
    'POST app/wallet/payouts/{payout}/stop' => ['can:payments.payments.read_own', 'throttle:api'],
    'GET app/people/{person}/dues' => ['can:payments.dues.pay_own', 'throttle:api', 'person:payments'],
    'GET app/dues/{due}/pay' => ['can:payments.dues.pay_own', 'throttle:api'],
    'POST app/dues/{due}/pay' => ['can:payments.dues.pay_own', 'throttle:booking_write'],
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
    // WP-13c: the money of doctors.
    'POST admin/money/left-shares/{earning}' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    'GET admin/money/withdrawals' => ['can_any:payments.withdrawals.decide,payments.payout_holds.lift', 'throttle:api'],
    'POST admin/money/withdrawals/{withdrawal}/decide' => ['can:payments.withdrawals.decide', 'step_up', 'throttle:api'],
    'POST admin/money/left-doctors/{doctor}/account' => ['can:payments.withdrawals.decide', 'step_up', 'throttle:api'],
    'POST admin/money/last-payouts/{doctor}' => ['can:payments.withdrawals.decide', 'step_up', 'throttle:api'],
    'POST admin/money/payout-holds/{doctor}' => ['can:payments.payout_holds.lift', 'step_up', 'throttle:api'],
    'POST admin/money/payout-holds/{doctor}/lift' => ['can:payments.payout_holds.lift', 'step_up', 'throttle:api'],
    'GET admin/money/batches' => ['can_any:payments.payout_runs.create,payments.payout_runs.approve', 'throttle:api'],
    'GET admin/money/batches/{run}' => ['can_any:payments.payout_runs.create,payments.payout_runs.approve', 'throttle:api'],
    'POST admin/money/batches' => ['can:payments.payout_runs.create', 'step_up', 'throttle:api'],
    'POST admin/money/batches/{run}/approve' => ['can:payments.payout_runs.approve', 'step_up', 'throttle:api'],
    'POST admin/money/batches/{run}/bank-list/{format}' => ['can:payments.payout_items.mark_paid', 'can:doctors.bank_details.read', 'step_up', 'throttle:exports'],
    'POST admin/money/batches/{run}/cancel' => ['can_any:payments.payout_runs.create,payments.payout_runs.approve', 'step_up', 'throttle:api'],
    'POST admin/money/batches/{run}/items/{item}/paid' => ['can:payments.payout_items.mark_paid', 'step_up', 'throttle:api'],
    'POST admin/money/batches/{run}/items/{item}/failed' => ['can:payments.payout_items.mark_paid', 'step_up', 'throttle:api'],
    'POST admin/money/batches/{run}/items/{item}/returned' => ['can:payments.payout_items.mark_paid', 'step_up', 'throttle:api'],
    'POST admin/money/batches/{run}/items/{item}/account' => ['can:payments.payout_items.mark_paid', 'can:doctors.bank_details.read', 'step_up', 'throttle:patient_lookup'],
    'GET admin/money/dues' => ['can:payments.dues.read', 'throttle:api'],
    'POST admin/money/dues/{due}/waive' => ['can:payments.dues.waive', 'step_up', 'throttle:api'],
    'POST admin/money/wallets/{user}/adjust' => ['can:payments.balances.adjust', 'step_up', 'throttle:api'],
    'GET admin/money/wallet-payouts' => ['can:payments.balances.adjust', 'throttle:api'],
    'POST admin/money/wallet-payouts/{payout}/ask' => ['can:payments.balances.adjust', 'step_up', 'throttle:api'],
    'POST admin/money/wallet-payouts/{payout}/refuse' => ['can:payments.balances.adjust', 'step_up', 'throttle:api'],
    'POST admin/money/wallet-payouts/{payout}/paid' => ['can:payments.balances.adjust', 'step_up', 'throttle:api'],
    'POST admin/money/wallet-payouts/{payout}/account' => ['can:payments.balances.adjust', 'step_up', 'throttle:patient_lookup'],
    'POST admin/money/wallet-payouts/{payout}/panel' => ['can:payments.refunds.issue', 'step_up', 'throttle:api'],
    // WP-13c: the bank and the books.
    'GET admin/money/bank-files' => ['can:payments.reconciliation.run', 'throttle:api'],
    'POST admin/money/bank-files' => ['can:payments.reconciliation.run', 'step_up', 'throttle:api'],
    'GET admin/money/differences' => ['can:payments.reconciliation.run', 'throttle:api'],
    'POST admin/money/differences/{difference}/solve' => ['can:payments.reconciliation.run', 'step_up', 'throttle:api'],
    'GET admin/money/ledger' => ['can:payments.ledger.read', 'throttle:api'],
    'GET admin/money/papers' => ['can:payments.ledger.read', 'throttle:api'],
    'GET admin/money/papers/{invoice}' => ['signed', 'can:payments.ledger.read', 'throttle:api'],
];

const PAY_APP_ROUTES = [
    'GET api/v1/bookings/{booking}/pay' => ['can:payments.checkout.pay', 'throttle:api'],
    'POST api/v1/bookings/{booking}/pay/quote' => ['can:payments.checkout.pay', 'can:perks.rewards.use', 'throttle:api'],
    'POST api/v1/bookings/{booking}/pay' => ['can:payments.checkout.pay', 'throttle:booking_write', Idempotency::class],
    'GET api/v1/service-orders/{order}/pay' => ['can:payments.checkout.pay', 'throttle:api'],
    'POST api/v1/service-orders/{order}/pay' => ['can:payments.checkout.pay', 'throttle:booking_write', Idempotency::class],
    'GET api/v1/doctor-chats/{chat}/checkout' => ['can:payments.checkout.pay', 'throttle:api'],
    'POST api/v1/doctor-chats/{chat}/checkout' => ['can:payments.checkout.pay', 'throttle:booking_write', Idempotency::class],
    'GET api/v1/payments/{payment}' => ['can:payments.checkout.pay', 'throttle:api'],
    'GET api/v1/me/payments' => ['can:payments.payments.read_own', 'throttle:api'],
    'GET api/v1/me/payments/{checkout}' => ['can:payments.payments.read_own', 'throttle:api'],
    'POST api/v1/me/payments/{checkout}/stop' => ['can:payments.checkout.pay', 'throttle:api', Idempotency::class],
    'POST api/v1/me/payments/{checkout}/refund-requests' => ['can:payments.refunds.request', 'throttle:booking_write', Idempotency::class],
    'GET api/v1/me/wallet' => ['can:payments.payments.read_own', 'throttle:api'],
    'GET api/v1/me/wallet/entries' => ['can:payments.payments.read_own', 'throttle:api'],
    'GET api/v1/me/dues' => ['can:payments.dues.pay_own', 'throttle:api'],
    'POST api/v1/me/dues/{due}/pay' => ['can:payments.dues.pay_own', 'throttle:booking_write', Idempotency::class],
    'GET api/v1/me/papers/{invoice}' => ['can:payments.payments.read_own', 'throttle:api'],
    'POST api/v1/me/refunds/{refund}/to-wallet' => ['can:payments.refunds.request', 'throttle:api', Idempotency::class],
];

/** The doctor and the own money (WP-13c). */
/** Beside a patient, inside an open session (WP-24). */
const PAY_HELP = [...PAY_ADMIN, 'can:accounts.assist.lookup_phone', 'can:payments.checkout.pay'];
const PAY_HELP_ROUTES = [
    'POST hw/sessions/{session}/bookings/{booking}/pay' => [InOpenSession::class, 'throttle:booking_write'],
    'GET hw/sessions/{session}/payments/{payment}/wait' => [InOpenSession::class, 'throttle:api'],
    'GET hw/sessions/{session}/payments/{payment}/state' => [InOpenSession::class, 'throttle:api'],
    'GET hw/practice-bank/{payment}' => ['throttle:api'],
    'POST hw/practice-bank/{payment}' => ['throttle:api'],
];

const PAY_CONSOLE_ROUTES = [
    'GET console/earnings' => ['can:payments.withdrawals.request', 'throttle:api'],
    'POST console/earnings/withdrawals' => ['can:payments.withdrawals.request', 'step_up', 'throttle:api'],
    'POST console/earnings/withdrawals/{withdrawal}/cancel' => ['can:payments.withdrawals.request', 'step_up', 'throttle:api'],
    'GET console/earnings/statements/{item}' => ['signed', 'can:payments.withdrawals.request', 'throttle:api'],
    'GET console/earnings/account' => ['can:payments.payout_account.change_own', 'throttle:api'],
    'PUT console/earnings/account' => ['can:payments.payout_account.change_own', 'step_up', 'throttle:api'],
];

const PAY_DOCTOR_APP_ROUTES = [
    'GET api/v1/doctor/me/earnings' => ['throttle:api'],
    'GET api/v1/doctor/me/withdrawals' => ['throttle:api'],
    'POST api/v1/doctor/me/withdrawals' => ['step_up', 'throttle:api', Idempotency::class],
];

/** Nobody is signed in here: no session, no form token. The only two. */
const PAY_BANK_ROUTES = [
    'POST webhooks/sslcommerz/ipn' => ['throttle:webhooks'],
    'GET|POST payments/sslcommerz/return/{result}' => ['throttle:public'],
];

/** @return array<string, array<int, string>> */
function pay13_wanted(): array
{
    // Each kind of request has its own right: the route asks for one of them, TwoPeople for the one of the row.
    $anyOf = 'can_any:'.implode(',', MoneyRights::agreeing());
    $approvals = array_fill_keys(['POST admin/money/approvals/{approval}/approve', 'POST admin/money/approvals/{approval}/refuse'], [$anyOf, 'step_up', 'throttle:api']);
    $with = static fn (array $before, array $routes): array => array_map(static fn (array $own): array => [...$before, ...$own], $routes);
    $approvals['POST admin/money/approvals/{approval}/account'] = ['can:doctors.bank_details.read', 'can_any:payments.withdrawals.decide,payments.payout_holds.lift', 'step_up', 'throttle:patient_lookup'];
    $all = [...$with(PAY_PATIENT, PAY_PATIENT_ROUTES), ...$with(PAY_ADMIN, [...PAY_ADMIN_ROUTES, ...$approvals]), ...$with(PAY_APP, PAY_APP_ROUTES),
        ...$with(PAY_CONSOLE, PAY_CONSOLE_ROUTES), ...$with(PAY_DOCTOR_APP, PAY_DOCTOR_APP_ROUTES), ...PAY_BANK_ROUTES,
        ...$with(PAY_HELP, PAY_HELP_ROUTES),
        // Back from the bank, for the patient or the health worker: it only sends on.
        'GET payments/{payment}/back' => ['web', 'auth', 'device-session', 'consent-current', 'auth-page', 'can:payments.checkout.pay', 'throttle:api']];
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
        ->and(array_key_exists('GET hw/practice-bank/{payment}', $found))->toBe($isThere)->and(array_key_exists('POST hw/practice-bank/{payment}', $found))->toBe($isThere)
        ->and($found)->toHaveKey('GET app/payments');
})->with([['testing', true], ['local', true], ['staging', false], ['production', false]]);

it('takes ids only where an address holds one, the three answers of the bank, and the two forms of a list', function (): void {
    foreach (pay13_routes() as $address => $route) {
        expect($route->getName())->not->toBeNull($address);
        foreach ($route->parameterNames() as $name) {
            $rule = '/^('.($route->wheres[$name] ?? '.*').')$/';
            expect(preg_match($rule, ['result' => 'success', 'format' => 'csv'][$name] ?? '0194b3a0-0000-7000-8000-0000000000aa'))->toBe(1, "{$address} {$name}")
                ->and(preg_match($rule, 'index.php'))->toBe(0, "{$address} {$name}");
        }
    }
});
