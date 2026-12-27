<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;

/**
 * The circles `side` and `side_payments` (plan-WP-15 decisions 8 and 9): the same question PersonSide answered when the message
 * was written, asked again when it leaves. A caregiver who was removed, or a parent whose child left the family, is not in it.
 */
final class SideStillHears implements MayStillHear
{
    public function __construct(private readonly PersonSide $side, private readonly Scope $scope) {}

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        return $personId !== null && in_array($userId, $this->side->userIds($personId, $this->scope), true);
    }
}
