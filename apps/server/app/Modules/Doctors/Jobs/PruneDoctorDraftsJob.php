<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\NightlyErasure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 03:45 Dhaka, every night (plan-WP-11 decision 11): an application nobody touched for `doctors.draft_keep_days` is erased on
 * the day its page names. Every save starts the days again.
 */
final class PruneDoctorDraftsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(NightlyErasure $night): void
    {
        $night->run('doctors.prune_drafts', DoctorStatus::Draft, DoctorStatus::ChangesRequested);
    }
}
