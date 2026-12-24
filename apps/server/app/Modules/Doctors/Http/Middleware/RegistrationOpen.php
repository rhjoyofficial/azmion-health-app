<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Middleware;

use App\Core\Settings\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Every form of the public doctor sign-up is not there while `doctors.registration_open` is off (plan-WP-11 decision 5). */
final class RegistrationOpen
{
    public function __construct(private readonly SettingsService $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isOpen()) {
            abort(404);
        }

        return $next($request);
    }

    public function isOpen(): bool
    {
        return $this->settings->bool('doctors.registration_open');
    }
}
