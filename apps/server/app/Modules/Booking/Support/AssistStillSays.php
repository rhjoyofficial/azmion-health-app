<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\MessageAbout;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\AssistSession;
use Carbon\CarbonImmutable;

/** Asked when "NAME helps you now" leaves: is the session still open, and does this login still decide for the patient? */
final readonly class AssistStillSays implements MayStillHear, StillTrue
{
    public function __construct(private PersonSide $side) {}

    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        return AssistSession::query()->whereKey($id)->where('status', 'open')->exists();
    }

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        return $personId !== null && in_array($userId, $this->side->userIds($personId, Scope::Manage), true);
    }
}
