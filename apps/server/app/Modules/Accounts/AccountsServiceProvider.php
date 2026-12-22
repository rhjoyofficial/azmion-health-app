<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\SentInvitations;
use App\Core\Auth\Contracts\ShareResolver;
use App\Core\Auth\Contracts\SignInGates;
use App\Core\Settings\SettingChanged;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\Invitations\EndSentInvitations;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Middleware\EnsureConsentCurrent;
use App\Modules\Accounts\Http\Middleware\RequireIfMatch;
use App\Modules\Accounts\Listeners\MoveWaitShortened;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Policies\PhoneChangeRequestPolicy;
use App\Modules\Accounts\Settings\ExportLinkWithinRetention;
use App\Modules\Accounts\Support\AccountsSignInGates;
use App\Modules\Accounts\Support\PersonAccess;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * M02 Accounts (plan-WP-07 decision 2): sign-up, the re-consent gate and the phone move. Answers the sign-in flow's
 * SignInGates (R9, replacing Core's fail-closed default; scoped because it reads the scoped SettingsService) and loads
 * the module's web and API route files. Accounts uses Foundation only through its Actions and the sign-in flow
 * (spec/01 section 3).
 */
final class AccountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(SignInGates::class, AccountsSignInGates::class);
        // plan-WP-08 decision 3: one class decides who may touch whose data, memoised for the request only. scoped(),
        // never singleton(), for PersonAccess and the two Core resolvers it answers, so no answer outlives its request
        // or job (BasePolicy takes the resolver from the container on every call).
        $this->app->scoped(PersonAccess::class);
        $this->app->scoped(ActingForResolver::class, fn (Application $app): PersonAccess => $app->make(PersonAccess::class));
        $this->app->scoped(ShareResolver::class, fn (Application $app): PersonAccess => $app->make(PersonAccess::class));
        // Review RW8AF, F1: the lock of an account ends the invitations it has sent.
        $this->app->bind(SentInvitations::class, EndSentInvitations::class);
        // plan-WP-08 decision 47: an export link never outlives its file.
        $this->app->tag([ExportLinkWithinRetention::class], SettingsService::CROSS_CHECKS);
    }

    public function boot(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('consent-current', EnsureConsentCurrent::class);
        // plan-WP-08 decision 8: the 428 of a versioned write sent without If-Match (three API routes only).
        $this->app->make(Router::class)->aliasMiddleware('if-match', RequireIfMatch::class);
        // plan-WP-08 decisions 2, 4 and 40: `{person}` is bound only through PersonAccess, under the scope the route names.
        $this->app->make(Router::class)->aliasMiddleware('person', BindPerson::class);

        // Review RW8D2, L-6: a wait of a number move under a day is told to every admin.
        Event::listen(SettingChanged::class, MoveWaitShortened::class);

        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
        // plan-WP-08 group D2: the admin pages of the module (web routes; there is no admin API) and the policy of a number move.
        Gate::policy(PhoneChangeRequest::class, PhoneChangeRequestPolicy::class);
        Route::middleware('web')->group(__DIR__.'/routes/admin.php');
    }
}
