<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\People\Contracts\SwitchedOffPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who is switched off (CR-28, plan-WP-08 decision 51), in ONE place: the person has a deletion request that was accepted
 * and has not ended. Nothing else stores it (`users.closed_at` only mirrors it for Foundation), nothing is remembered
 * between two questions, and it says nothing about who may keep the record (PersonAccess, Scope::SwitchedOffRecord).
 */
final class SwitchedOff implements SwitchedOffPeople
{
    /** %s: the person. The words stand in the text, so the planner can use the index of the open requests. */
    private const string OFF = "EXISTS (SELECT 1 FROM data_rights_requests off_r WHERE off_r.person_id = %s AND off_r.type = 'deletion' AND off_r.status = 'switched_off')";

    /** The question as an SQL condition for a list. $person is written in the code, never input: a column or a placeholder. */
    public static function sql(string $person): string
    {
        return sprintf(self::OFF, $person);
    }

    /**
     * "A person who can be shown" for a raw query: not removed, not erased, not switched off. Person::open() is this text.
     *
     * @param  string  $persons  the table `persons` or its alias, written in the code
     */
    public static function openSql(string $persons): string
    {
        return "({$persons}.deleted_at IS NULL AND {$persons}.erased_at IS NULL AND NOT ".self::sql("{$persons}.id").')';
    }

    public function isOff(string $personId): bool
    {
        return Str::isUuid($personId) && (bool) DB::scalar('SELECT '.self::sql('?'), [$personId]);
    }
}
