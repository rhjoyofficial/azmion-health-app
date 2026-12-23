<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Support\CaregiverLinks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Hourly (plan-WP-08 decision 15): moves active links past `valid_until` to `expired`, revokes the grants of those links and
 * takes the caregiver role from whoever has no other live link. PersonAccess reads the end date itself, so the access
 * stopped at that moment, not here. Idempotent: CaregiverLinks::expire() is one conditional UPDATE per link. The repair
 * at the end syncs every account whose side roles disagree with the memberships and links.
 */
final class ExpireCaregiverLinksJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public function handle(Clock $clock, CaregiverLinks $links, SyncPatientSideRoles $roles): void
    {
        CaregiverLink::query()->where('status', 'active')->where('valid_until', '<=', $clock->now())
            ->chunkById(self::AT_ONCE, function ($passed) use ($links, $roles): void {
                foreach ($passed as $link) {
                    DB::transaction(function () use ($link, $links, $roles): void {
                        $links->lockLogins($link);
                        if ($links->expire($link)) {
                            $roles->handle(User::query()->findOrFail($link->caregiver_user_id));
                        }
                    }, 2);
                }
            });
        $roles->repair();
    }
}
