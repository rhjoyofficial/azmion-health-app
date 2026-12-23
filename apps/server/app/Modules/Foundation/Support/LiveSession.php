<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Modules\Foundation\Models\DeviceSession;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The account is active and this request's device session is not signed out, both read after the user row is written:
 * a lock alone would let the other side read an old snapshot at REPEATABLE READ (repo CLAUDE.md, 12 Dec). The device row is
 * read with a lock for the same reason. A caller without a device session (a job, the console) is asked for the account only.
 */
final class LiveSession implements StillSignedIn
{
    public function __construct(private readonly AuditContext $context) {}

    public function assert(string $userId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the answer holds only inside a transaction');
        }
        $active = DB::update("UPDATE users SET status = status WHERE id = ? AND status = 'active'", [$userId]) === 1;
        $device = $this->context->deviceSessionId();
        if (! $active || ($device !== null && ! $this->live($userId, $device))) {
            throw new AuthenticationException;
        }
    }

    private function live(string $userId, string $device): bool
    {
        return DeviceSession::query()->whereKey($device)->where('user_id', $userId)
            ->whereNull('revoked_at')->whereNull('ended_at')->sharedLock()->first(['id']) !== null;
    }
}
