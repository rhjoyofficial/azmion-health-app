<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Modules\Accounts\Models\Person;

/**
 * The names of patient accounts (plan-WP-08 decision 45): the display name of the account's own person, one query for a
 * whole page. An account without a person, or whose person was removed or erased, is left out: the caller shows its own fallback.
 */
final class PatientDisplayNames implements DisplayNamesForKind
{
    public function kind(): string
    {
        return 'patient';
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function namesFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $names = [];
        foreach (Person::query()->present()->whereIn('user_id', $userIds)->get(['user_id', 'display_name']) as $person) {
            $names[(string) $person->user_id] = $person->display_name;
        }

        return $names;
    }
}
