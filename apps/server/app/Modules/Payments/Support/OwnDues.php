<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;

/** Whose open dues a login may see and pay: its own, those of a child it manages, and those of whom it cares for with the scope `payments`. */
final class OwnDues
{
    public function __construct(private readonly PersonAccess $people) {}

    /** What was only shared with somebody is never money, and a health worker who helps never pays an old due. */
    public function mayPay(User $user, string $personId): bool
    {
        $this->people->forget();

        return ! in_array($this->people->basis($user, $personId, Scope::Payments), [null, PersonBasis::Shared, PersonBasis::Assisted], true);
    }
}
