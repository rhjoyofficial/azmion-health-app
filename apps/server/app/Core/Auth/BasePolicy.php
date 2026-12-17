<?php

declare(strict_types=1);

namespace App\Core\Auth;

use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Core\Auth\Contracts\ShareResolver;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Container;

/**
 * Base of every module policy (record rules, spec/03 principle 1, FR-FND-01). Abstract because modules
 * extend it; it holds no ability of its own.
 *
 * Deny by default: an ability the policy does not define is refused by the Gate; guests are refused unless
 * a method takes ?User on purpose; before() can only refuse, never grant (final, returns false or null).
 * A record the user may not see answers notFound() (404), so a guessed id leaks nothing (T08).
 */
abstract class BasePolicy
{
    /** One scope word, as `access_grants.scope` writes them: `bookings`, `vault_all`, `act_for`. Never empty, never a wildcard. */
    private const string SCOPE_WORD = '/\\A[a-z][a-z0-9_]*\\z/';

    /** Runs before every ability of the policy. It may refuse early; it can never allow. */
    final public function before(User $user, string $ability, mixed ...$arguments): ?false
    {
        return $this->refuseEarly($user, $ability) ? false : null;
    }

    /** Override to refuse every ability for some users (for example a locked account). */
    protected function refuseEarly(User $user, string $ability): bool
    {
        return false;
    }

    /** The answer for a record the user may not see: 404, never 403. */
    protected function notFound(): Response
    {
        return Response::denyAsNotFound();
    }

    /**
     * Family adult or caregiver acting for this person, for this scope (RL-04, RL-05). The scope has no default:
     * say what the ability is about (`'bookings'`, `'payments'`, `'vault_all'` ...), so a caregiver who was given
     * another scope gets no. A scope that is not one plain lower-case word (empty, `*`, a list) is answered no
     * here, before any resolver is asked.
     */
    protected function actingFor(User $user, string $personId, string $scope): bool
    {
        if (preg_match(self::SCOPE_WORD, $scope) !== 1) {
            return false;
        }

        return $this->resolve(ActingForResolver::class)->actsFor($user, $personId, $scope);
    }

    /** Doctor of a consult with this person, inside the consult window (RL-01 a). */
    protected function hasConsultWith(User $user, string $personId): bool
    {
        return $this->resolve(ConsultAccessResolver::class)->hasConsultWith($user, $personId);
    }

    /** A live share from this person to the user for this scope, or for one item (RL-01 b). */
    protected function hasShare(User $user, string $personId, string $scope, ?string $itemId = null): bool
    {
        return $this->resolve(ShareResolver::class)->hasShare($user, $personId, $scope, $itemId);
    }

    /** An open break-glass window on this person (RL-03, A16). */
    protected function isEmergencyAccess(User $user, string $personId): bool
    {
        return $this->resolve(EmergencyAccessResolver::class)->hasOpenWindow($user, $personId);
    }

    /**
     * Looked up on every call (not in the constructor), so a module's binding or a test's swap always counts.
     *
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return T
     */
    private function resolve(string $contract): object
    {
        return Container::getInstance()->make($contract);
    }
}
