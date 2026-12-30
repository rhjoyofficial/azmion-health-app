<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Enums\CallRole;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Who asks others into a call (plan-WP-16 decision 6): the patient, or a manager of the family for them. For everybody else there is no such page. */
final class MayInvite
{
    /** @throws NotFoundHttpException */
    public static function assert(CallRole $role): void
    {
        if ($role !== CallRole::Patient && $role !== CallRole::Guardian) {
            throw new NotFoundHttpException;
        }
    }
}
