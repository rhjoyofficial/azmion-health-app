<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\Notify\Notifier;
use App\Core\Time\Clock;
use App\Modules\Foundation\Backups\BackupsCheck;
use App\Modules\Foundation\Models\ServiceCheck;
use App\Modules\Foundation\Support\SecurityNotices;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells every active admin when a part of the backups turns red: at once, then once a day while it stays so, and once when it is well
 * again (main, 31 Dec 2026). Not the alarm phones: those ring for a patient in danger, so that everybody runs when they ring.
 *
 * It lives inside the app. When the whole app is down nobody hears of it from here; that takes a watcher on another machine.
 */
final class WatchBackupsJob implements ShouldQueue
{
    use Queueable;

    public const string RED = 'staff.%s_red';

    public const string WELL = 'staff.backup_well';

    public int $tries = 1;

    public function handle(BackupsCheck $check, Notifier $notifier, Clock $clock): void
    {
        $now = $clock->now();
        $red = $check->red();
        foreach (BackupsCheck::ALL as $part) {
            $since = $this->redSince($part);
            ServiceCheck::query()->create(['service' => $part, 'checked_at' => $now, 'ok' => ! isset($red[$part])]);
            if (isset($red[$part])) {
                $days = (int) floor(($since ?? $now)->diffInDays($now));
                $this->tell($notifier, sprintf(self::RED, $part), "{$part}:".($since ?? $now)->getTimestamp().":{$days}");
            } elseif ($since !== null) {
                $this->tell($notifier, self::WELL, "{$part}:{$since->getTimestamp()}:well");
            }
        }
    }

    /** When the part turned red that is red until now; null when it was well at the last look, or nobody has looked yet. */
    private function redSince(string $part): ?CarbonImmutable
    {
        $wasWell = ServiceCheck::query()->where('service', $part)->where('ok', true)->max('checked_at');
        $since = ServiceCheck::query()->where('service', $part)->where('ok', false)->when($wasWell !== null, fn ($query) => $query->where('checked_at', '>', $wasWell))->min('checked_at');

        return is_string($since) ? CarbonImmutable::parse($since) : null;
    }

    private function tell(Notifier $notifier, string $key, string $once): void
    {
        foreach (SecurityNotices::activeAdmins() as $admin) {
            $notifier->notify($admin, $key, [], once: "{$key}:{$once}:{$admin->id}");
        }
    }
}
