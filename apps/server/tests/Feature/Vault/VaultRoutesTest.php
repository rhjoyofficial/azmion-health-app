<?php

declare(strict_types=1);

use App\Modules\Vault\Http\Middleware\BackToRecords;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
 * The route table of plan-WP-18, as data: every vault route with the permission, limiter, person rule and step-up it
 * carries, in the order they run after the sign-in checks. A route that is not here fails too.
 */

const VAULT_WEB_PATIENT = ['web', 'auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'];
const VAULT_WEB_CONSOLE = ['web', 'auth', 'device-session', 'surface:console', 'idle', 'auth-page'];

const VAULT_WEB_ADMIN = ['web', 'auth', 'device-session', 'surface:admin', 'idle', 'auth-page'];
const VAULT_API = ['api', 'auth:sanctum', 'token-fresh'];

const VAULT_ROUTES = [
    'GET app/vault' => ['read', 'throttle:api', 'person:vault_all'],
    'GET app/vault/files/{file}' => ['read', 'throttle:vault_files'],
    'GET app/people/{person}/vault' => ['read', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/add' => ['upload', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/items/{item}' => ['read', 'throttle:api', 'person:vault_all', 'back'],
    'POST app/people/{person}/vault/uploads' => ['upload', 'throttle:upload', 'person:vault_all'],
    'POST app/people/{person}/vault/uploads/{upload}/pages' => ['upload', 'throttle:upload_pages', 'person:vault_all'],
    'POST app/people/{person}/vault/uploads/{upload}/original' => ['upload', 'throttle:upload', 'person:vault_all'],
    'DELETE app/people/{person}/vault/uploads/{upload}' => ['upload', 'throttle:api', 'person:vault_all'],
    'POST app/people/{person}/vault/items' => ['upload', 'throttle:api', 'person:vault_all'],
    'PATCH app/people/{person}/vault/items/{item}' => ['upload', 'throttle:api', 'person:vault_all', 'back'],
    'DELETE app/people/{person}/vault/items/{item}' => ['delete', 'throttle:api', 'person:vault_all', 'back', 'step_up'],
    'GET app/people/{person}/vault/timeline' => ['read', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/shares' => ['read', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/shares/new' => ['share', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/shares/doctors' => ['share', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/shares/doctors/{doctor}' => ['share', 'throttle:api', 'person:vault_all'],
    'POST app/people/{person}/vault/shares' => ['share', 'throttle:api', 'person:vault_all'],
    'POST app/people/{person}/vault/shares/{grant}/extend' => ['share', 'throttle:api', 'person:vault_all'],
    'DELETE app/people/{person}/vault/shares/{grant}' => ['stop', 'throttle:api', 'person:vault_all'],
    'DELETE app/people/{person}/vault/shares/doctors/{doctor}' => ['stop', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/values' => ['read', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/values/{type}' => ['read', 'throttle:api', 'person:vault_all'],
    // The key for the source that is sent is asked by RecordValuesRequest (ValuesPagesTest).
    'POST app/people/{person}/vault/values' => ['read', 'throttle:vault_values', 'person:vault_all'],
    'DELETE app/people/{person}/vault/values/{value}' => ['log', 'throttle:api', 'person:vault_all'],
    'GET app/people/{person}/vault/alerts/{alert}' => ['read', 'throttle:api', 'person:vault_all'],

    'GET console/critical-alerts' => ['answer', 'throttle:api'],
    'GET console/critical-alerts/{alert}' => ['answer', 'throttle:api'],
    'POST console/critical-alerts/{alert}/acknowledge' => ['answer', 'throttle:api'],
    'POST console/critical-alerts/{alert}/take-over' => ['answer', 'throttle:api'],
    'POST console/critical-alerts/{alert}/outcome' => ['answer', 'throttle:api'],
    'POST console/critical-alerts/{alert}/phone' => ['answer', 'throttle:api'],
    'POST console/critical-alerts/{alert}/call' => ['answer', 'throttle:booking_write'],
    'GET console/shared-records' => ['read', 'throttle:api'],
    'GET console/shared-records/{person}' => ['read', 'throttle:api'],
    'GET console/shared-records/{person}/items/{item}' => ['read', 'throttle:api'],
    'GET console/vault/files/{file}' => ['read', 'throttle:vault_files'],

    // A report of a partner lab, into the record of the person of its order (plan-WP-22 decision 15).
    'GET admin/partner/orders/{order}/report' => ['lab_report', 'throttle:api'],
    'POST admin/partner/orders/{order}/report' => ['lab_report', 'throttle:partner_actions'],
    'POST admin/partner/orders/{order}/report/uploads' => ['lab_report', 'throttle:upload'],
    'POST admin/partner/orders/{order}/report/uploads/{upload}/pages' => ['lab_report', 'throttle:upload_pages'],
    'DELETE admin/partner/orders/{order}/report/uploads/{upload}' => ['lab_report', 'throttle:partner_actions'],
    'POST admin/partner/orders/{order}/report/{item}/withdraw' => ['lab_report', 'throttle:partner_actions'],

    'GET api/v1/me/vault-items' => ['read', 'throttle:api', 'person:vault_all'],
    'POST api/v1/me/vault-items' => ['upload', 'throttle:api', 'person:vault_all', 'idempotency'],
    'GET api/v1/me/timeline' => ['read', 'throttle:api', 'person:vault_all'],
    'GET api/v1/me/shares' => ['read', 'throttle:api', 'person:vault_all'],
    'POST api/v1/me/shares' => ['share', 'throttle:api', 'person:vault_all', 'idempotency'],
    'GET api/v1/profiles/{person}/vault-items' => ['read', 'throttle:api', 'person:vault_all'],
    'POST api/v1/profiles/{person}/vault-items' => ['upload', 'throttle:api', 'person:vault_all', 'idempotency'],
    'GET api/v1/profiles/{person}/vault-items/{item}' => ['read', 'throttle:api', 'person:vault_all'],
    'PATCH api/v1/profiles/{person}/vault-items/{item}' => ['upload', 'throttle:api', 'if-match', 'person:vault_all'],
    'DELETE api/v1/profiles/{person}/vault-items/{item}' => ['delete', 'throttle:api', 'if-match', 'person:vault_all', 'step_up'],
    'GET api/v1/profiles/{person}/vault-items/{item}/pages' => ['read', 'throttle:api', 'person:vault_all'],
    'POST api/v1/profiles/{person}/uploads' => ['upload', 'throttle:upload', 'person:vault_all'],
    'POST api/v1/profiles/{person}/uploads/{upload}/pages' => ['upload', 'throttle:upload_pages', 'person:vault_all'],
    'POST api/v1/profiles/{person}/uploads/{upload}/original' => ['upload', 'throttle:upload', 'person:vault_all'],
    'DELETE api/v1/profiles/{person}/uploads/{upload}' => ['upload', 'throttle:api', 'person:vault_all'],
    'GET api/v1/profiles/{person}/timeline' => ['read', 'throttle:api', 'person:vault_all'],
    'GET api/v1/profiles/{person}/shares' => ['read', 'throttle:api', 'person:vault_all'],
    'POST api/v1/profiles/{person}/shares' => ['share', 'throttle:api', 'person:vault_all', 'idempotency'],
    'POST api/v1/profiles/{person}/shares/{grant}/extend' => ['share', 'throttle:api', 'person:vault_all'],
    'DELETE api/v1/profiles/{person}/shares/{grant}' => ['stop', 'throttle:api', 'person:vault_all'],
    'GET api/v1/me/observations' => ['read', 'throttle:api', 'person:vault_all'],
    'POST api/v1/me/observations' => ['read', 'throttle:vault_values', 'person:vault_all', 'idempotency'],
    'GET api/v1/profiles/{person}/observations' => ['read', 'throttle:api', 'person:vault_all'],
    'POST api/v1/profiles/{person}/observations' => ['read', 'throttle:vault_values', 'person:vault_all', 'idempotency'],
    'DELETE api/v1/profiles/{person}/observations/{value}' => ['log', 'throttle:api', 'person:vault_all'],
    'GET api/v1/observation-types' => ['read', 'throttle:api'],
    'GET api/v1/duty/critical-alerts' => ['answer', 'throttle:api'],
    'GET api/v1/duty/critical-alerts/{alert}' => ['answer', 'throttle:api'],
    'POST api/v1/duty/critical-alerts/{alert}/acknowledge' => ['answer', 'throttle:api'],
    'POST api/v1/duty/critical-alerts/{alert}/take-over' => ['answer', 'throttle:api'],
    'POST api/v1/duty/critical-alerts/{alert}/outcome' => ['answer', 'throttle:api'],
    'POST api/v1/duty/critical-alerts/{alert}/phone' => ['answer', 'throttle:api'],
    'GET api/v1/vault/files/{file}' => ['read', 'throttle:vault_files'],
    'GET api/v1/doctor/shared-with-me' => ['read', 'throttle:api'],
    'GET api/v1/doctor/shared-with-me/{person}/items' => ['read', 'throttle:api'],
    'GET api/v1/doctor/shared-with-me/{person}/items/{item}' => ['read', 'throttle:api'],
];

/** The words of the table that stand for a longer middleware. */
const VAULT_ROUTE_WORDS = [
    // Guards nothing: it leads a 404 of a paper that is gone to the list, behind the person rule (walk of 26 Dec, L2).
    'back' => BackToRecords::class,
    'read' => 'can:vault.records.read',
    'upload' => 'can:vault.items.upload',
    'delete' => 'can:vault.items.delete_own',
    'share' => 'can:vault.shares.create',
    'stop' => 'can:vault.shares.revoke',
    'lab_report' => 'can:services.lab_reports.upload',
    'log' => 'can:vault.wellness.log',
    'answer' => 'can:vault.critical_alerts.acknowledge',
    'idempotency' => 'App\Core\Http\Middleware\Idempotency',
];

/** @return list<string> what stands before the permission of this route */
function vaultRouteSignIn(string $route): array
{
    $uri = explode(' ', $route)[1];
    $app = fn (string $check, string $abilities): array => [...VAULT_API, "Laravel\\Sanctum\\Http\\Middleware\\{$check}:{$abilities}"];

    return match (true) {
        str_starts_with($uri, 'app/') => VAULT_WEB_PATIENT,
        str_starts_with($uri, 'console/') => VAULT_WEB_CONSOLE,
        str_starts_with($uri, 'admin/') => VAULT_WEB_ADMIN,
        str_starts_with($uri, 'api/v1/doctor/') => [...$app('CheckAbilities', 'app:doctor'), 'consent-current'],
        str_starts_with($uri, 'api/v1/duty/') => [...$app('CheckForAnyAbility', 'app:doctor'), 'consent-current'],
        str_starts_with($uri, 'api/v1/vault/') => [...$app('CheckForAnyAbility', 'app:patient,app:doctor'), 'consent-current'],
        default => [...$app('CheckForAnyAbility', 'app:patient'), 'consent-current'],
    };
}

/** @return array<string, RoutingRoute> "GET app/vault" => the route, for every route of the Vault module */
function vaultRoutes(): array
{
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->getActionName(), 'App\Modules\Vault\\')) {
            $found[array_values(array_diff($route->methods(), ['HEAD']))[0].' '.$route->uri()] = $route;
        }
    }

    return $found;
}

it('has exactly the routes of the table', function (): void {
    expect(array_keys(vaultRoutes()))->toEqualCanonicalizing(array_keys(VAULT_ROUTES));
});

it('guards each route exactly as the table says', function (string $route, array $guards): void {
    $middleware = vaultRoutes()[$route]->gatherMiddleware();

    expect($middleware)->toBe([...vaultRouteSignIn($route), ...array_map(fn (string $guard): string => VAULT_ROUTE_WORDS[$guard] ?? $guard, $guards)]);
})->with(array_map(fn (string $route): array => [$route, VAULT_ROUTES[$route]], array_combine(array_keys(VAULT_ROUTES), array_keys(VAULT_ROUTES))));

it('takes only a uuid for an id, and only the letters of a code', function (): void {
    foreach (vaultRoutes() as $name => $route) {
        expect(array_diff($route->parameterNames(), array_keys($route->wheres)))->toBe([], $name);
    }
});

it('asks for a step-up on deleting an upload and on nothing else (decision 46, CR-29)', function (): void {
    $asking = array_keys(array_filter(vaultRoutes(), fn (RoutingRoute $route): bool => in_array('step_up', $route->gatherMiddleware(), true)));

    expect($asking)->toEqualCanonicalizing(['DELETE app/people/{person}/vault/items/{item}', 'DELETE api/v1/profiles/{person}/vault-items/{item}']);
});
