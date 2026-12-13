<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * M02 Accounts (plan-WP-07 decision 2): sign-up, the re-consent gate and the phone move. Loads the module's web and
 * API route files. Accounts uses Foundation only through its Actions (spec/01 section 3).
 */
final class AccountsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
    }
}
