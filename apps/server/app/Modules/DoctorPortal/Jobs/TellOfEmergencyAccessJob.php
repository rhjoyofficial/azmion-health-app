<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Modules\DoctorPortal\Support\EmergencyNotices;
use App\Modules\Foundation\Support\EmergencyReviews;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Every minute: an emergency access has ended, so the patient's own side hears that there was one (plan-WP-19 decision 23). Not before: the
 * doctor may be with the patient. Each is told in a transaction of its own, once.
 */
final class TellOfEmergencyAccessJob implements ShouldQueue
{
    use Queueable;

    private const int MOST = 100;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Default);
    }

    public function handle(EmergencyReviews $reviews, EmergencyNotices $notices, SettingsService $settings): void
    {
        if (! $settings->bool('access.emergency_notify_patient')) {
            return;
        }
        foreach ($reviews->toTell(self::MOST) as $accessId) {
            DB::transaction(function () use ($reviews, $notices, $accessId): void {
                $case = $reviews->told($accessId);
                if ($case !== null) {
                    $notices->ended($case);
                }
            });
        }
    }
}
