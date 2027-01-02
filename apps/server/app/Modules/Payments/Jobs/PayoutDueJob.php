<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Notify\NotificationLink;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\PayoutPlan;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * At nine in the morning: is today a day of the payout plan, and do agreed withdrawals stand in no batch? Then finance hears it, once that day
 * (plan-WP-24 decision 13). It makes no batch and pays nothing.
 */
final class PayoutDueJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public function handle(PayoutPlan $plan, MoneyNotices $notices, Clock $clock): void
    {
        $oldest = $plan->isToday() ? $plan->waiting()->orderBy('decided_at')->orderBy('id')->value('id') : null;
        if ($oldest !== null) {
            $notices->finance(PayoutPlan::RIGHT, MoneyNotices::FOR_FINANCE_BATCH_DUE, new NotificationLink('withdrawal_request', (string) $oldest), DhakaTime::date($clock->now()));
        }
    }
}
