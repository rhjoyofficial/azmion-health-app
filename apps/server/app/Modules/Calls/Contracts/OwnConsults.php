<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

use App\Models\User;

/** Nobody of the office acts on a consult of their own (plan-WP-16 decisions 33, 36 and 38). One rule, asked by every door that needs it. */
interface OwnConsults
{
    /** Was this human the doctor of it, somebody of the patient's side, or in the room? */
    public function isOwn(User $user, string $consultId): bool;

    /**
     * The same question about many.
     *
     * @param  list<string>  $consultIds
     * @return list<string> the own ones
     */
    public function among(User $user, array $consultIds): array;
}
