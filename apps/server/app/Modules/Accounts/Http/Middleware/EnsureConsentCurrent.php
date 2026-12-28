<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Middleware;

use App\Core\Http\ProblemDetails;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\PersonGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `consent-current` (plan-WP-07 decision 33, FR-ACC-08): while `users.consent_check_due` is set (a new required
 * version was published) and the person has not accepted it, every page sends the browser to `/app/consent/renew`;
 * the API and the live line answer 403 `consent_required`. It holds patient accounts only; any other account passes.
 *
 * Deny by default (B-N3): every signed-in route a patient can reach carries this alias, listed after the sign-in
 * checks and before the permission check. The only routes without it are the ones named, each with its reason, in
 * tests/Feature/Accounts/ConsentGateRoutesTest.php (the renew page, sign-out, keep-alive, the PIN check, the device
 * list). That test walks the real route list, so a new signed-in route without the gate fails it.
 */
final class EnsureConsentCurrent
{
    public function __construct(private readonly ConsentStatus $consent, private readonly PersonGuard $guard, private readonly Clock $clock) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || $user->account_kind !== 'patient' || ! $user->consent_check_due) {
            return $next($request);
        }
        if ($this->consent->isCurrent($user) && $this->clear($user)) {
            $user->setAttribute('consent_check_due', false)->syncOriginalAttribute('consent_check_due');

            return $next($request);
        }
        // The live line is asked for by a script of a page: it needs an answer, not another page.
        if ($request->is('api/*', 'broadcasting/*')) {
            return ProblemDetails::response($request, 403, 'consent_required', (string) __('auth_errors.consent_required'));
        }

        return redirect('/app/consent/renew', 303);
    }

    /**
     * plan-WP-08 decision 25: the flag is cleared as soon as the person is found current, so the consent queries do not
     * run on every later request of every patient after one publish. Asked again under the person lock and with the texts
     * held (review of group C, M3): a withdrawal or a publish that commits in between keeps its flag.
     *
     * @return bool false when the consent is not current any more
     */
    private function clear(User $user): bool
    {
        return DB::transaction(function () use ($user): bool {
            $personId = $this->consent->personId($user);
            if ($personId === null) {
                return false;
            }
            $this->guard->lock($personId);
            $this->consent->hold();
            if (! $this->consent->isCurrentFor($personId)) {
                return false;
            }
            DB::table('users')->where('id', $user->id)->where('consent_check_due', true)
                ->update(['consent_check_due' => false, 'updated_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);

            return true;
        }, 2);
    }
}
