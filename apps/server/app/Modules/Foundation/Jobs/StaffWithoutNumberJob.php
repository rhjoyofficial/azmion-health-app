<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffDisplayNames;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Names to every admin, once a day, each active staff login that holds a staff role and has no phone number. Where two people are needed
 * (a refund, a large sum) one human with two logins is known by the number alone, so such a login could be its own second person.
 * GrantRole gives no staff role without a number; this finds the login that got here by another way, or was there before that rule.
 */
final class StaffWithoutNumberJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const string NOTICE = 'security.staff_without_number';

    public int $tries = 3;

    /** @var list<int> seconds between the tries (spec/01 section 7) */
    public array $backoff = [60, 300, 900];

    public function handle(Notifier $notifier, StaffDisplayNames $names, Clock $clock): void
    {
        $logins = array_values(DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')->whereNull('u.phone_hash')
            ->whereExists(fn ($held) => $held->selectRaw('1')->from('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('r.account_kind', 'staff'))
            ->orderBy('u.id')->pluck('u.id')->map(fn (mixed $id): string => (string) $id)->all());
        if ($logins === []) {
            return;
        }
        $day = DhakaTime::date($clock->now());
        $shown = $names->namesFor($logins);
        foreach (SecurityNotices::activeAdmins() as $admin) {
            foreach ($logins as $id) {
                $notifier->notify($admin, self::NOTICE, ['name' => $shown[$id] ?? $id], new NotificationLink('staff_login', $id), channels: [], once: self::NOTICE.":{$id}:{$day}:{$admin->id}");
            }
        }
    }
}
