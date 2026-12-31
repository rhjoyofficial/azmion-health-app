<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Is the data of the patient of this consult deleted? Then nobody writes a word about them any more. */
final class PatientOfConsult
{
    /** Holds the row of the person until the transaction ends, before any row of the case: a deletion that runs is waited for, one that comes waits for us. */
    public static function isErased(string $consultId): bool
    {
        return self::isPersonErased((string) DB::table('consults')->where('id', $consultId)->value('person_id'));
    }

    /** The same, for whoever knows the person. */
    public static function isPersonErased(string $personId): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Asked in the transaction that writes.');
        }

        return DB::table('persons')->where('id', $personId)->sharedLock()->value('erased_at') !== null;
    }
}
