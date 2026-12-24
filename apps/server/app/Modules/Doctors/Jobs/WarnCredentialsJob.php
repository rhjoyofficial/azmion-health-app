<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Doctors\Actions\Review\WarnCredentials;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 08:00 Dhaka, every day (plan-WP-11 decision 17): "your document ends soon" and "your document has ended", each once.
 * Doctor by doctor, so one bad row never stops the run. Which doctors have something to be told is asked again inside.
 */
final class WarnCredentialsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(WarnCredentials $warn): void
    {
        $doctorIds = DB::table('doctor_credentials as c')->join('doctors as d', 'd.id', '=', 'c.doctor_id')
            ->whereIn('d.status', ['approved', 'suspended'])->whereNotNull('c.expires_on')
            ->where(fn ($query) => $query->where('c.status', 'expired')->orWhere(fn ($live) => $live->where('c.status', 'verified')->whereNull('c.warned_at')))
            ->distinct()->orderBy('c.doctor_id')->pluck('c.doctor_id')->all();
        $counts = ['doctors' => count($doctorIds), 'due' => 0, 'expired' => 0, 'failed' => 0];
        foreach ($doctorIds as $doctorId) {
            try {
                $told = $warn->handle((string) $doctorId);
                $counts['due'] += $told['due'];
                $counts['expired'] += $told['expired'];
            } catch (Throwable $e) {
                $counts['failed']++;
                report($e);
            }
        }
        Log::info('doctors.warn_credentials', $counts);
    }
}
