<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Notify\Contracts\StillTrue;
use App\Modules\Calls\Models\CallDrop;
use Carbon\CarbonImmutable;

/** "The doctor is gone, we hold your time": true until the doctor is back or the case is answered. */
final class DropStillOpen implements StillTrue
{
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        return CallDrop::query()->whereKey($id)->whereNull('reconnected_at')->whereNull('outcome')->exists();
    }
}
