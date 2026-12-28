<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Notify\Contracts\StillTrue;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Carbon\CarbonImmutable;

/** The warning about a number move is true while somebody may still approve it (plan-WP-15 decision 13). */
final class OpenMoveText implements StillTrue
{
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        return PhoneChangeRequest::query()->whereKey($id)->whereIn('status', ['pending', 'verified'])->exists();
    }
}
