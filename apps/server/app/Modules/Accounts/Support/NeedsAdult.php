<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Person;
use LogicException;

/**
 * Is this person too young to speak for themselves (`accounts.own_account_age`)? The call asks it (plan-WP-16 decision 6): only yes or
 * no leaves this class, never the birth date. A person without a row has no call.
 */
final class NeedsAdult
{
    public function __construct(private readonly BirthDate $birthDates) {}

    public function is(string $personId): bool
    {
        $person = Person::query()->find($personId, ['id', 'birth_date', 'user_id']) ?? throw new LogicException("person {$personId} has no row");

        // A dependant whose age nobody wrote down counts as a child: better one adult too many in the room than a child alone.
        return $person->birth_date === null ? $person->user_id === null : ! $this->birthDates->hasOwnAccountAge($person->birth_date);
    }
}
