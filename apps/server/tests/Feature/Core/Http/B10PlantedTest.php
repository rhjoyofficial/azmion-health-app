<?php

declare(strict_types=1);

use App\Core\Http\Middleware\SiteRobotsHeader;
use Illuminate\Support\Facades\Route;
use Tests\Support\SiteRouteRules;

/*
 * Plan review R2-16 of WP-10: SiteRobotsHeader also marks the request as an anonymous website request (its SITE_REQUEST
 * attribute), and code behind the mark never asks who is reading. So it must never stand on a signed-in route.
 */

beforeEach(function (): void {
    Route::get('/_test/site-placement/planted', fn (): string => 'x')->middleware([SiteRobotsHeader::class, 'web', 'auth']);
});

it('stands on no registered route together with a session or any sign-in middleware', function (): void {
    expect(SiteRouteRules::signedInSiteRoutes(Route::getRoutes()->getRoutes()))->toBe([]);
});

