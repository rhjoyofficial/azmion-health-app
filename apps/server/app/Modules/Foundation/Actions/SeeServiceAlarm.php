<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\ServiceAlarm;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * "I have seen it" (AD-59, spec/04 step 5): the alarm is not repeated any more. Only an admin: whoever else reads the page is not told of
 * an alarm, and must not silence it for those who are. A second press changes nothing.
 */
final readonly class SeeServiceAlarm
{
    public function __construct(private AuditLogger $audit, private Clock $clock) {}

    public function handle(User $admin, string $alarmId): void
    {
        if (! self::may($admin)) {
            throw new AuthorizationException;
        }
        DB::transaction(function () use ($admin, $alarmId): void {
            $alarm = ServiceAlarm::query()->whereKey($alarmId)->lockForUpdate()->firstOrFail();
            if ($alarm->seen_at !== null || $alarm->ended_at !== null) {
                return;
            }
            $now = $this->clock->now();
            $alarm->forceFill(['seen_at' => $now, 'seen_by' => $admin->id])->save();
            $this->audit->audit('service_alarm.seen', $alarm, ['seen_at' => null], ['seen_at' => $now->toIso8601ZuluString('microsecond'), 'service' => $alarm->service]);
        }, 2);
    }

    public static function may(User $user): bool
    {
        return in_array($user->id, array_column(SecurityNotices::activeAdmins(), 'id'), true);
    }
}
