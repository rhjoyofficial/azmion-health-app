<?php

declare(strict_types=1);

// The website's addresses that are no page (plan-WP-10 decisions 4, 5 and 13). No session, no cookie set.

use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Http\PagePolicy;
use App\Core\Http\SiteRequest;
use App\Modules\Web\Http\Controllers\PolicyReportController;
use App\Modules\Web\Http\Controllers\RobotsController;
use App\Modules\Web\Http\Controllers\RootRedirectController;
use App\Modules\Web\Http\Controllers\SitemapController;
use Illuminate\Support\Facades\Route;

Route::get('/', RootRedirectController::class)->middleware([SiteRobotsHeader::class, 'throttle:site'])->name('home');

// A counter of its own, so that a page with a fault never uses up what its reader may ask.
Route::post(PagePolicy::REPORTS, PolicyReportController::class)->middleware([SiteRobotsHeader::class, 'throttle:20,1,policy-reports'])->name('policy-reports');

Route::middleware(SiteRequest::FEEDS)->group(function (): void {
    Route::get('sitemap.xml', SitemapController::class)->name('site.sitemap');
    Route::get('robots.txt', RobotsController::class)->name('site.robots');
});
