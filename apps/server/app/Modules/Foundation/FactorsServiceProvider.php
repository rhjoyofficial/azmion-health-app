<?php

declare(strict_types=1);

namespace App\Modules\Foundation;

use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Files\Events\FileScanned;
use App\Core\Settings\SettingChanged;
use App\Modules\Foundation\Http\Middleware\RequireFreshStepUp;
use App\Modules\Foundation\Listeners\TellOfRefusedFile;
use App\Modules\Foundation\Listeners\TwoStepListChanged;
use App\Modules\Foundation\Support\EmergencyWindows;
use App\Modules\Foundation\Support\StepUpGateImpl;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The sign-in factors part of M01 (plan-WP-07 group B): binds the real step-up gate over Core's fail-closed default,
 * names the `step_up` middleware, and listens for a narrowed two-step role list (R11). Registered right after
 * FoundationServiceProvider in bootstrap/providers.php.
 */
final class FactorsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: the answer depends on the request's user and device session.
        $this->app->scoped(StepUpGate::class, StepUpGateImpl::class);
        // plan-WP-19 decision 22: who holds an open emergency access.
        $this->app->bind(EmergencyAccessResolver::class, EmergencyWindows::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('step_up', RequireFreshStepUp::class);
        Event::listen(SettingChanged::class, TwoStepListChanged::class);
        Event::listen(FileScanned::class, TellOfRefusedFile::class);
    }
}
