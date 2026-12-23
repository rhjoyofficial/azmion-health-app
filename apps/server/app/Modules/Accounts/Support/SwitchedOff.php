<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\People\Contracts\SwitchedOffPeople;
use App\Modules\Accounts\Models\DataRightsRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who is switched off (CR-28, plan-WP-08 decision 51), in ONE place: the person has a deletion request that was accepted
 * and has not ended. Nothing else stores it (`users.closed_at` only mirrors it for Foundation), nothing is remembered
 * between two questions, and it says nothing about who may keep the record (PersonAccess, Scope::SwitchedOffRecord).
 */
final class SwitchedOff implements SwitchedOffPeople
{
    /**
     * The question as an SQL condition for a list. The words stand in the text, so the planner can use the index of the
     * open requests. $person is written in the code, never input: a column or a placeholder.
     *
     * @param  literal-string  $person
     * @return literal-string
     */
    public static function sql(string $person): string
    {
        return "EXISTS (SELECT 1 FROM data_rights_requests off_r WHERE off_r.person_id = {$person} AND off_r.type = 'deletion' AND off_r.status = 'switched_off')";
    }

    /**
     * "A person who is still there" for a raw query: not removed and not erased. Somebody who is switched off is still
     * there: they may come back, so what others gave them, and their name in it, stays (decision 51). Person::present().
     *
     * @param  literal-string  $persons  the table `persons` or its alias, written in the code
     * @return literal-string
     */
    public static function presentSql(string $persons): string
    {
        return "({$persons}.deleted_at IS NULL AND {$persons}.erased_at IS NULL)";
    }

    /**
     * "A person who can be shown" for a raw query: not removed, not erased, not switched off. Person::open() is this text.
     *
     * @param  literal-string  $persons  the table `persons` or its alias, written in the code
     * @return literal-string
     */
    public static function openSql(string $persons): string
    {
        return '('.self::presentSql($persons).' AND NOT '.self::sql("{$persons}.id").')';
    }

    /**
     * The accepted deletion of each of these people who is switched off, by person id.
     *
     * @param  list<string>  $personIds
     * @return array<string, DataRightsRequest>
     */
    public static function requestsOf(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }

        return DataRightsRequest::query()->where('type', 'deletion')->where('status', 'switched_off')->whereIn('person_id', $personIds)->get()->keyBy('person_id')->all();
    }

    public function isOff(string $personId): bool
    {
        return Str::isUuid($personId) && (bool) DB::scalar('SELECT '.self::sql('?'), [$personId]);
    }
}
