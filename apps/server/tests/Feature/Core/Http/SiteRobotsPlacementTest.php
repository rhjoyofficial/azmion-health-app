<?php

declare(strict_types=1);

use App\Core\Http\Middleware\SiteRobotsHeader;
use Illuminate\Support\Facades\Route;
use Tests\Support\SiteRouteRules;

/*
 * Plan review R2-16 of WP-10: SiteRobotsHeader also marks the request as an anonymous website request (its SITE_REQUEST
 * attribute), and code behind the mark never asks who is reading. So it must never stand on a signed-in route.
 */

it('says in the first line of its doc block that it marks an anonymous request and never stands on a signed-in route', function (): void {
    $doc = (string) (new ReflectionClass(SiteRobotsHeader::class))->getDocComment();
    $first = trim(explode("\n", $doc)[1] ?? '');

    expect($first)->toContain('anonymous website request')
        ->and($first)->toContain('never stand on a signed-in route');
});

it('stands on no registered route together with a session or any sign-in middleware', function (): void {
    expect(SiteRouteRules::signedInSiteRoutes(Route::getRoutes()->getRoutes()))->toBe([]);
});

it('would find such a route: a planted one is named, whether the middleware comes by group, alias or class', function (array $middleware, string $named): void {
    $planted = Route::get('/_test/site-placement/planted', fn (): string => 'x')->middleware($middleware);

    expect(SiteRouteRules::signedInSiteRoutes([$planted]))->toHaveCount(1)
        ->and(SiteRouteRules::signedInSiteRoutes([$planted])[0])->toContain('_test/site-placement/planted')->toContain($named)
        // The whole route table is read, so the planted route is found among the real ones too.
        ->and(SiteRouteRules::signedInSiteRoutes(Route::getRoutes()->getRoutes()))->toHaveCount(1);
})->with([
    'the web group' => [[SiteRobotsHeader::class, 'web'], 'StartSession'],
    'the web group first' => [['web', SiteRobotsHeader::class], 'StartSession'],
    'auth' => [[SiteRobotsHeader::class, 'auth'], 'Authenticate'],
    'auth with a guard' => [[SiteRobotsHeader::class, 'auth:sanctum'], 'Authenticate'],
    'a permission' => [[SiteRobotsHeader::class, 'can:settings.edit'], 'Authorize'],
    'any of some permissions' => [[SiteRobotsHeader::class, 'can_any:settings.edit,cms.edit'], 'CanAny'],
    'a surface' => [[SiteRobotsHeader::class, 'surface:admin'], 'EnsureSurface'],
    'a device session' => [[SiteRobotsHeader::class, 'device-session'], 'EnsureDeviceSessionActive'],
    'a guest page of a sign-in surface' => [[SiteRobotsHeader::class, 'guest-surface:app'], 'GuestSurface'],
    'a step-up' => [[SiteRobotsHeader::class, 'step_up'], 'RequireFreshStepUp'],
]);

it('leaves a public website route and an ordinary signed-in route alone', function (): void {
    $site = Route::get('/_test/site-placement/site', fn (): string => 'x')->middleware([SiteRobotsHeader::class, 'throttle:media']);
    $signedIn = Route::get('/_test/site-placement/signed-in', fn (): string => 'x')->middleware(['web', 'auth', 'can:settings.edit']);

    expect(SiteRouteRules::signedInSiteRoutes([$site, $signedIn]))->toBe([]);
});
