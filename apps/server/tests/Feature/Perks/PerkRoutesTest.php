<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
 * The routes of the office of the perks as data (plan-WP-14, "Routes"): who looks, who changes, and the proof before each change. A route that
 * is not listed fails here first.
 */

const PERK14_LOOK = ['web', 'auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:perks.settings.manage'];

const PERK14_ADDRESSES = [
    'coupons' => ['', '/{coupon}/end', '/{coupon}/off', '/{coupon}/on', '/{coupon}/uses'],
    'steps' => ['/{kind}', '/{kind}/{step}/names', '/{kind}/{step}/off', '/{kind}/{step}/on', '/{kind}/{step}/terms'],
];

it('has exactly these routes, each with its keys and its limiter in this order', function (): void {
    $wanted = [];
    foreach (PERK14_ADDRESSES as $page => $writes) {
        $wanted["GET admin/perks/{$page}"] = [...PERK14_LOOK, 'throttle:api'];
        foreach ($writes as $write) {
            $wanted["POST admin/perks/{$page}{$write}"] = [...PERK14_LOOK, 'can:settings.edit', 'step_up', 'throttle:api'];
        }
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
        expect($route->getName())->toStartWith('admin.perks.', $address);
    }
});
