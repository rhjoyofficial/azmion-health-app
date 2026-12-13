<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Core\Auth\Contracts\StepUpGate;
use App\Modules\Foundation\Support\AuthProblem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware alias `step_up` (plan-WP-07 decision 25): the action behind it needs a fresh step-up (StepUpGate).
 * Without one nothing runs:
 * - API (and any JSON caller): 403 problem+json, code `step_up_required`;
 * - Inertia page: 303 back to the page with the session flash `auth_problem` = {code: step_up_required} (shared as the
 *   `problem` prop), which the step-up dialog catches; after the dialog's POST /step-up it sends the action again.
 * No URL ever carries the intent.
 */
final class RequireFreshStepUp
{
    public function __construct(private readonly StepUpGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->gate->isFresh()) {
            return $next($request);
        }

        return AuthProblem::stepUpRequired()->render($request);
    }
}
