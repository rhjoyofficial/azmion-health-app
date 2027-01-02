<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

/*
 * The routes of the perks as data (plan-WP-14, "Routes"): who looks, who changes, and the proof before each change. A route that
 * is not listed fails here first.
 */

const PERK14_LOOK = ['web', 'auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:perks.settings.manage'];

const PERK14_ADDRESSES = [
    'coupons' => ['', '/{coupon}/end', '/{coupon}/off', '/{coupon}/on', '/{coupon}/uses'],
    'earn-rules' => ['', '/{rule}/off', '/{rule}/on'],
    'steps' => ['/{kind}', '/{kind}/{step}/names', '/{kind}/{step}/off', '/{kind}/{step}/on', '/{kind}/{step}/terms'],
    'tokens' => [],
];

/** The own login in the app (WP-14b); `true` = a write with its own key against sending twice. */
const PERK14_APP = ['me/invite-code' => false, 'me/loyalty' => false, 'me/perks' => false, 'me/reward-tokens/ledger' => false, 'invites/redeem' => true];

const PERK14_APP_KEYS = ['api', 'auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page', 'can:perks.rewards.use', 'throttle:api'];

it('has exactly these routes, each with its keys and its limiter in this order', function (): void {
    $wanted = [];
    foreach (PERK14_ADDRESSES as $page => $writes) {
        $wanted["GET admin/perks/{$page}"] = [...PERK14_LOOK, 'throttle:api'];
        foreach ($writes as $write) {
            $wanted["POST admin/perks/{$page}{$write}"] = [...PERK14_LOOK, 'can:settings.edit', 'step_up', 'throttle:api'];
        }
    }
    foreach (PERK14_APP as $path => $isWrite) {
        $wanted[($isWrite ? 'POST' : 'GET')." api/v1/{$path}"] = $isWrite ? [...PERK14_APP_KEYS, Idempotency::class] : PERK14_APP_KEYS;
    }
    ksort($wanted);
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->getActionName(), 'App\Modules\Perks\\')) {
            $found[implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri()] = $route;
        }
    }
    ksort($found);

    expect(array_map(static fn (RoutingRoute $route): array => $route->gatherMiddleware(), $found))->toBe($wanted);
    foreach ($found as $address => $route) {
        expect($route->getName())->toStartWith(str_contains($address, ' api/') ? 'api.' : 'admin.perks.', $address);
    }
});
