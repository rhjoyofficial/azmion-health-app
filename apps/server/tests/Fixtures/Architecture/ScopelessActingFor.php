<?php

declare(strict_types=1);

namespace Tests\Fixtures\Architecture;

use App\Core\Auth\BasePolicy;
use App\Core\Auth\Contracts\ActingForResolver;
use App\Models\User;

/**
 * Planted violations for the rule "nobody asks 'acting for' without a scope" (tests/Architecture/RulesTest.php).
 * Never run and never loaded by the app: the rule's own test reads this file as text. It must report every line
 * marked BAD, at that line, and no other line.
 */
final class ScopelessActingFor extends BasePolicy
{
    private const string SCOPE = 'bookings';

    public function bad(User $user, string $personId, ActingForResolver $resolver, string $scope): void
    {
        $this->actingFor($user, $personId); // BAD: no scope
        $resolver->actsFor($user, $personId); // BAD: no scope
        $this->actingFor($user, $personId, ''); // BAD: empty
        $this->actingFor($user, $personId, '*'); // BAD: wildcard
        $this->actingFor($user, $personId, 'vault_*'); // BAD: wildcard
        $this->actingFor($user, $personId, ' '); // BAD: blank
        $this->actingFor(...[$user, $personId, $scope]); // BAD: spread
        $ask = $this->actingFor(...); // BAD: taken as a callable
        $resolver?->actsFor(user: $user, personId: $personId); // BAD: named arguments, no scope
        $this->actingFor($user, $personId, scope: ''); // BAD: named and empty
        $this->actingFor($user, $personId, null); // BAD: null
        $this->actingFor($user, $personId, 'Bookings'); // BAD: not a plain lower-case word
        $this->actingFor( // BAD: no scope, over several lines (a trailing comma is not a scope)
            $user,
            $personId,
        );
    }

    public function good(User $user, string $personId, ActingForResolver $resolver, string $scope): void
    {
        $this->actingFor($user, $personId, 'bookings');
        $resolver->actsFor($user, $personId, 'vault_all');
        // A variable or a constant: BasePolicy checks the value when it runs.
        $this->actingFor($user, $personId, $scope);
        $this->actingFor($user, $personId, self::SCOPE);
        $this->actingFor(scope: 'payments', personId: $personId, user: $user);
        // Commas inside an argument do not split it.
        $this->actingFor($user, $this->personOf($user, [$personId, 'x'][0]), 'consults');
        $this->actingFor(
            $user,
            $personId,
            'act_for',
        );
    }

    /** A declaration is not a call. */
    public function actsFor(User $user, string $personId): bool
    {
        return false;
    }

    private function personOf(User $user, string $personId): string
    {
        return $personId;
    }
}
