<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\Consult;

/** May this login still come into the call it is called to? A consult hidden from them since, a link that ended: no text any more. */
final class RingStillShown implements MayStillHear
{
    public function __construct(private readonly MayEnter $mayEnter) {}

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $ring = $about === null ? null : CallRing::query()->with('callSession')->find($about->id);
        $consult = $ring?->callSession === null ? null : Consult::query()->find($ring->callSession->consult_id);
        $user = User::query()->find($userId);

        return $consult !== null && $user !== null && $this->mayEnter->role($user, $consult) !== null;
    }
}
