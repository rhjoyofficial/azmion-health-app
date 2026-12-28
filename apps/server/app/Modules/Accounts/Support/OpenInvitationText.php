<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Notify\Contracts\StillTrue;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\AccountInvitation;
use Carbon\CarbonImmutable;

/** "You have an invitation" is true while it can still be answered (plan-WP-15 decision 13). */
final class OpenInvitationText implements StillTrue
{
    public function __construct(private readonly Clock $clock) {}

    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        return AccountInvitation::query()->whereKey($id)->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.uP'))->exists();
    }
}
