<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Actions\Review\ExpireCredentials;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 00:05 Dhaka, every night (plan-WP-11 decision 17): documents whose last day is over end, and a doctor without a
 * registration stops working, before the first patient of the day. Doctor by doctor, each in a transaction of its own, so
 * one bad row never stops the night's run. Run twice it finds nothing the second time.
 */
final class ExpireCredentialsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, ExpireCredentials $expire): void
    {
        $doctorIds = DB::table('doctor_credentials')->where('status', 'verified')->where('expires_on', '<', DhakaTime::date($clock->now()))
            ->distinct()->orderBy('doctor_id')->pluck('doctor_id')->all();
        $counts = ['doctors' => count($doctorIds), 'documents' => 0, 'failed' => 0];
        foreach ($doctorIds as $doctorId) {
            try {
                $counts['documents'] += $expire->handle((string) $doctorId);
            } catch (Throwable $e) {
                $counts['failed']++;
                report($e);
            }
        }
        Log::info('doctors.expire_credentials', $counts);
    }
}
