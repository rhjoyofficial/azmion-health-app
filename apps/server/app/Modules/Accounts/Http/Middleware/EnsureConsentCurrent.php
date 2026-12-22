<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Middleware;

use App\Core\Http\ProblemDetails;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `consent-current` (plan-WP-07 decision 33, FR-ACC-08): while `users.consent_check_due` is set (a new required
 * version was published) and the person has not accepted it, every page sends the browser to `/app/consent/renew`;
 * the API answers 403 `consent_required`. It holds patient accounts only; any other account passes.
 *
 * Deny by default (B-N3): every signed-in route a patient can reach carries this alias, listed after the sign-in
 * checks and before the permission check. The only routes without it are the ones named, each with its reason, in
 * tests/Feature/Accounts/ConsentGateRoutesTest.php (the renew page, sign-out, keep-alive, the PIN check, the device
 * list). That test walks the real route list, so a new signed-in route without the gate fails it.
 */
final class EnsureConsentCurrent
{
    public function __construct(private readonly ConsentStatus $consent, private readonly Clock $clock) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || $user->account_kind !== 'patient' || ! $user->consent_check_due) {
            return $next($request);
        }
        if ($this->consent->isCurrent($user)) {
            // plan-WP-08 decision 25: the flag is cleared as soon as the person is found current, so the consent queries
            // do not run on every later request of every patient after one publish.
            DB::table('users')->where('id', $user->id)->where('consent_check_due', true)
                ->update(['consent_check_due' => false, 'updated_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
            $user->setAttribute('consent_check_due', false)->syncOriginalAttribute('consent_check_due');

            return $next($request);
        }
        if ($request->is('api/*')) {
            return ProblemDetails::response($request, 403, 'consent_required', (string) __('auth_errors.consent_required'));
        }

        return redirect('/app/consent/renew', 303);
    }
}
