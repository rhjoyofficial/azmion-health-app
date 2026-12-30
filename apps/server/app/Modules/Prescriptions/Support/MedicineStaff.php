<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use Illuminate\Contracts\Auth\Access\Gate;
use InvalidArgumentException;

/** A person named on the command line for the medicine lists: a living staff account that may edit them. */
final class MedicineStaff
{
    public function __construct(private readonly Gate $gate) {}

    /** @throws InvalidArgumentException */
    public function named(string $email): User
    {
        $user = User::query()->where('account_kind', 'staff')->where('status', 'active')->where('email', $email)->first();
        if ($user === null || ! $this->gate->forUser($user)->allows(RxPermissions::CONTENTS)) {
            throw new InvalidArgumentException("{$email}: no active staff account that may edit the medicine lists");
        }

        return $user;
    }
}
