<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AccessLogger;
use App\Modules\Accounts\Models\Person;

/** The access log for a page about a person as a whole, for a module that may not use the Accounts models. The caller has asked for the right. */
final readonly class PersonReads
{
    public function __construct(private AccessLogger $log) {}

    /** One line when somebody else than the person reads; none for the own records. */
    public function wasRead(string $personId, PersonBasis $basis): void
    {
        if ($basis !== PersonBasis::Own) {
            $this->log->log($personId, Person::query()->findOrFail($personId), PersonAccess::accessBasis($basis));
        }
    }
}
