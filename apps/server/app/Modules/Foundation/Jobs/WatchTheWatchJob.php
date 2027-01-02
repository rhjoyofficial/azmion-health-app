<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\Time\Clock;
use App\Modules\Foundation\Models\ServiceCheck;
use App\Modules\Foundation\Watch\Probe;
use App\Modules\Foundation\Watch\Probes;
use App\Modules\Foundation\Watch\ServiceAlarms;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The watch is looked at by the clock of our jobs, and the clock by the watch: either one tells when the other has died. Both gone at
 * once is for the watcher outside (infra/server/runbooks/watch.md).
 */
final class WatchTheWatchJob implements ShouldQueue
{
    use Queueable;

    public const string WATCH = 'watch';

    private const int BELIEVED_MINUTES = 3;

    public int $tries = 1;

    public function handle(ServiceAlarms $alarms, Clock $clock): void
    {
        $isAlive = ServiceCheck::query()->where('service', Probes::DATABASE)->where('checked_at', '>=', $clock->now()->subMinutes(self::BELIEVED_MINUTES))->exists();

        $alarms->look(self::WATCH, new Probe($isAlive ? null : 'nobody has looked at the services for three minutes'));
    }
}
