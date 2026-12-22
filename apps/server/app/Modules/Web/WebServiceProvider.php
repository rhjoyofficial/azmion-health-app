<?php

declare(strict_types=1);

namespace App\Modules\Web;

use App\Core\Http\SiteRequest;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * M15 Web (plan-WP-09): the public API reads of the apps and the website, GET /api/v1/meta/app-config and the CMS
 * reads (decisions 28 and 45). The lead wrote this provider in step 1; group D owns routes/api.php.
 * The public website (plan-WP-10): its pages in the group `site`; site-meta.php names the middleware of each route itself.
 */
final class WebServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');

        Route::group([], __DIR__.'/routes/site-meta.php');
        Route::middleware(SiteRequest::PAGES)->group(__DIR__.'/routes/site-doctors.php');
        Route::middleware(SiteRequest::PAGES)->group(__DIR__.'/routes/site-cms.php');
    }
}
