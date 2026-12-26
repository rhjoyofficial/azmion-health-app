<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\People\Contracts\SwitchedOffPeople;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Accounts\Support\SwitchedOff;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * The one question before every path of the Vault that destroys something (plan-WP-18 decision 53): no live legal hold and
 * no switched-off account. Purge, abandon, expiry and sweep ask for() under PersonRow::lock(), the lock a hold takes too.
 * One exception: VaultSection::erase(), whose caller has asked for the hold and whose person is still switched off.
 */
final class MayDestroy
{
    public function __construct(
        private readonly LegalHolds $holds,
        private readonly SwitchedOffPeople $off,
    ) {}

    public function for(string $personId): bool
    {
        return ! $this->holds->blocks($personId) && ! $this->off->isOff($personId);
    }

    /**
     * The same question as a condition of a query, for a job that takes a limited number of rows: people who must wait never
     * fill its run. Each row is asked again with for() under the lock.
     *
     * @template TQuery of Builder|EloquentBuilder<covariant \Illuminate\Database\Eloquent\Model>
     *
     * @param  TQuery  $query
     * @param  literal-string  $person  the column with the person id and its table (`files.owner_person_id`), written in the code
     * @return TQuery
     */
    public static function onlyFree(Builder|EloquentBuilder $query, string $person): Builder|EloquentBuilder
    {
        $query->whereRaw('NOT '.LegalHolds::sql($person))->whereRaw('NOT '.SwitchedOff::sql($person));

        return $query;
    }
}
