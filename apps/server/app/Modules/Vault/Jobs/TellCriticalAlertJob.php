<?php

declare(strict_types=1);

namespace App\Modules\Vault\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\DutyRoster;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells the doctors who are there now that an alert waits (plan-WP-18 decision 31). When this job is lost the alert is still in their list,
 * and the escalation runs without any queue.
 */
final class TellCriticalAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param  string  $valueId  the value that raised the alert or joined it: each one is told once */
    public function __construct(public readonly string $alertId, public readonly string $valueId)
    {
        $this->onQueue(QueueName::Critical);
    }

    public function handle(DutyRoster $roster, AlertNotices $notices): void
    {
        $alert = CriticalAlert::query()->whereNull('acknowledged_at')->find($this->alertId);
        if ($alert === null) {
            return;
        }
        foreach ($roster->doctorsNow() as $doctor) {
            $notices->waiting($doctor, $alert, $this->valueId);
        }
    }
}
