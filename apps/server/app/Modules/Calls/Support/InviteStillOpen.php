<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Notify\Contracts\StillTrue;
use App\Modules\Calls\Models\CallInvite;
use Carbon\CarbonImmutable;

/** Does the code in this SMS still open something? Asked when it leaves: an invitation taken back meanwhile sends none. */
final class InviteStillOpen implements StillTrue
{
    public function __construct(private readonly Invitations $invitations) {}

    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        $invite = CallInvite::query()->find($id);

        return $invite !== null && $this->invitations->takesACode($invite);
    }
}
