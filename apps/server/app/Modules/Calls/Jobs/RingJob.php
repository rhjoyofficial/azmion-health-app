<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Models\CallRing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Ends the bells nobody answered after `calls.ring_seconds` (plan-WP-16 decision 16). It sends nothing: the SMS is one of WP-15. */
final class RingJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 25;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Calls);
    }

    public function handle(SettingsService $settings, Clock $clock): void
    {
        $now = $clock->now();
        CallRing::query()->whereNull('ended_at')->where('rung_at', '<=', $now->subSeconds($settings->int('calls.ring_seconds')))
            ->update(['ended_at' => $now, 'updated_at' => $now]);
    }
}
