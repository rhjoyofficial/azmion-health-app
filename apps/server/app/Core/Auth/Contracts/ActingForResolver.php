<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * May this user act for this person, for this scope (family adult for a dependant, caregiver within the scope the
 * patient chose; spec/03 RL-04, RL-05)? Bound to a deny-all default until the Accounts module plugs in.
 *
 * The scope has no default (shared base of WP-08 and WP-09, review R2): a caregiver who was given only "pay" must
 * not pass a booking question, so nobody can ask "may this user act for this person" without saying for what.
 * $scope is one plain lower-case word, the vocabulary of `access_grants.scope` plus the words Accounts adds
 * (`bookings`, `payments`, `vault_all`, `act_for`, `manage` ...). An implementation answers false for a scope it
 * does not know. `tests/Architecture/RulesTest.php` refuses a call without a scope, or with an empty or wildcard one.
 */
interface ActingForResolver
{
    public function actsFor(User $user, string $personId, string $scope): bool;
}
