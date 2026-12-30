<?php

declare(strict_types=1);

namespace App\Modules\Calls\Broadcasting;

use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Support\Str;

/** `private-consults.{id}`: whoever may come into the call may hear that something is new in it (plan-WP-16, "Live channels"). */
final class ConsultChannel
{
    public function __construct(private readonly MayEnter $mayEnter) {}

    public function join(User $user, string $consult): bool
    {
        $found = Str::isUuid($consult) ? Consult::query()->find(strtolower($consult)) : null;

        return $found !== null && $this->mayEnter->role($user, $found) !== null;
    }
}
