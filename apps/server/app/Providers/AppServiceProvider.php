<?php

declare(strict_types=1);

namespace App\Providers;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthReport;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        $this->configureRateLimits();
    }

    /**
     * Named rate limits used by routes (FR-FND-05).
     */
    protected function configureRateLimits(): void
    {
        RateLimiter::for('health', fn (Request $request): Limit => Limit::perMinute(
            config()->integer('health.rate_limit_per_minute'),
        )->by((string) $request->ip()));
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
