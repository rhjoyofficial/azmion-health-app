<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Models\User;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;

/**
 * For other modules (Accounts' phone move, decision 38): append one `auth_events` row and queue a security notice
 * after commit, through Foundation, which owns both. In the caller's transaction.
 */
final class RecordSecurityEvent
{
    public function __construct(private readonly SecondStepLock $lock) {}

    /** @param array<string, string|int> $values */
    public function handle(User $user, string $event, ?string $noticeKey = null, array $values = []): void
    {
        $this->lock->event($user->id, $event, null);
        if ($noticeKey !== null) {
            SecurityNotices::sendAfterCommit($user, $noticeKey, $values);
        }
    }
}
