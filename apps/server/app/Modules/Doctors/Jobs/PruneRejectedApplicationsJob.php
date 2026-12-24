<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\ApplicationFiles;
use App\Modules\Doctors\Support\NightlyErasure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 03:50 Dhaka, every night (plan-WP-11 decision 11): a rejected application is erased on the day the review page names, the
 * NID pictures with it. Before that it queues again whatever file outlived an erasure of an earlier night; after it, it
 * removes the working data of doctors who left while something stopped that (decision 19).
 */
final class PruneRejectedApplicationsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(NightlyErasure $night): void
    {
        foreach (ApplicationFiles::leftBehind() as $doctorId => $fileIds) {
            DeleteApplicationFilesJob::queueFor($doctorId, $fileIds);
        }
        $night->run('doctors.prune_rejected', DoctorStatus::Rejected);
        $night->removeLeft('doctors.left_data');
    }
}
