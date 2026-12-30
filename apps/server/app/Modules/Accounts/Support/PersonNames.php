<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Str;

/**
 * The names people gave themselves, for a page that says who did something. Null or no entry when there is none: never a masked
 * phone in its place. It asks nobody's right: the caller has asked who may see the page.
 */
final class PersonNames
{
    /**
     * @param  array<array-key, string>  $userIds
     * @return array<string, string> by login
     */
    public function ofLogins(array $userIds): array
    {
        return Person::query()->whereIn('user_id', array_values($userIds))->whereNotNull('display_name')->pluck('display_name', 'user_id')->all();
    }

    /** The first name: all of it that a doctor sees whom the patient has not said yes to (plan-WP-19 decision 16). */
    public static function first(?string $name): ?string
    {
        return $name === null ? null : (Str::before(Str::squish($name), ' ') ?: null);
    }

    public function ofPerson(string $personId): ?string
    {
        return Person::query()->whereKey($personId)->value('display_name');
    }

    /** The person who signs in with this login; null for a login without one. */
    public function personOf(string $userId): ?string
    {
        return Person::query()->where('user_id', $userId)->value('id');
    }

    /**
     * @param  array<array-key, string>  $personIds
     * @return array<string, string> the own login of each person who has one, by person
     */
    public function loginsOf(array $personIds): array
    {
        return Person::query()->whereIn('id', array_values(array_unique($personIds)))->whereNotNull('user_id')->pluck('user_id', 'id')->all();
    }
}
