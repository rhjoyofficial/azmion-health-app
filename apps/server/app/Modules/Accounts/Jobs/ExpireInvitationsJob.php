<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\AccountInvitation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Hourly (plan-WP-08 decision 15): moves pending invitations past `expires_at` to `expired`, of every kind. Accepting reads
 * the time itself, so this only tidies up: late, twice or never, nobody gets in. Each row is moved by one conditional
 * UPDATE with its audit row, so a second run (or an answer that came first) changes nothing. Then the role repair.
 */
final class ExpireInvitationsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public function handle(Clock $clock, AuditLogger $audit, SyncPatientSideRoles $roles): void
    {
        $now = $clock->now();
        AccountInvitation::query()->where('status', 'pending')->where('expires_at', '<=', $now)
            ->chunkById(self::AT_ONCE, function ($rows) use ($now, $audit): void {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($row, $now, $audit): void {
                        $changed = AccountInvitation::query()->whereKey($row->id)->where('status', 'pending')->update(['status' => 'expired', 'updated_at' => $now]);
                        if ($changed === 1) {
                            $audit->audit('invitation.expired', $row, before: ['status' => 'pending'], after: ['status' => 'expired']);
                        }
                    });
                }
            });
        $roles->repair();
    }
}
