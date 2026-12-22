<?php

declare(strict_types=1);

namespace App\Providers;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthReport;
use App\Http\Errors\ErrorPages;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(HealthReport::class, function (Application $app): HealthReport {
            /** @var list<class-string<HealthCheck>> $classes */
            $classes = config()->array('health.checks');

            return new HealthReport(array_map(
                fn (string $class): HealthCheck => $app->make($class),
                $classes,
            ));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->loadJsonTranslations();

        // R15: web errors render the kit's ErrorPage (App\Http\Errors\ErrorPages).
        Inertia::handleExceptionsUsing(ErrorPages::handle(...));

        // plan-WP-10 decision 9: script and style addresses are /build/..., never built from the Host header of the
        // request. Not app.asset_url: Inertia would hash that text instead of the build, and a new build would no longer
        // reload an open page.
        Vite::createAssetPathsUsing(fn (string $path): string => '/'.ltrim($path, '/'));
    }

    /**
     * One JSON file per namespace and language: lang/json/<namespace>/{bn,en}.json (plan-WP-06
     * decision 14). Parallel work never edits the same file; the browser loads the same files.
     */
    protected function loadJsonTranslations(): void
    {
        foreach (glob(lang_path('json/*'), GLOB_ONLYDIR) ?: [] as $folder) {
            Lang::addJsonPath($folder);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
