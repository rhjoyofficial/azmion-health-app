<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Core\Settings\Models\SettingDefinition;
use App\Modules\Foundation\Http\Middleware\RequireFreshStepUp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * STEP "when needs_step_up" of the settings writes (plan-WP-09 routes table): the `step_up` check of plan-WP-07
 * decision 25, for a key whose definition needs one, before any input is read. Runs after the route's `can:`, so a
 * person without the edit right gets the 403, not a step-up dialog. The service checks again on the write.
 */
final class SettingStepUp
{
    public function __construct(private readonly RequireFreshStepUp $stepUp) {}

    public function handle(Request $request, Closure $next): Response
    {
        $setting = $request->route('setting');
        if ($setting instanceof SettingDefinition && $setting->needs_step_up) {
            return $this->stepUp->handle($request, $next);
        }

        return $next($request);
    }
}
