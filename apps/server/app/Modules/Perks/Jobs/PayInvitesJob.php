<?php

declare(strict_types=1);

namespace App\Modules\Perks\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Perks\Actions\PayInvites;
use App\Modules\Perks\Models\InviteCode;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * On the first day of a month the inviters are paid (plan-WP-14 decision 7). It runs on the first seven days: when the server was off on the
 * first, the next day does it. A friend is asked once a month, so the other days find nobody.
 */
final class PayInvitesJob implements ShouldQueue
{
    use Queueable;

    public const int LAST_DAY = 7;

    public const int AT_ONCE = 500;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueName::Reports->value);
    }

    public function handle(PayInvites $pay, Clock $clock): void
    {
        $today = DhakaTime::toDhaka($clock->now());
        if ($today->day > self::LAST_DAY || $pay->reward() === 0) {
            return;
        }
        $month = $today->startOfMonth();
        // Whoever left us gets nothing any more; their friends stay unasked.
        InviteCode::query()->whereHas('owner', static fn ($owner) => $owner->where('status', 'active'))
            ->whereHas('redemptions', static fn ($open) => $open->whereNull('qualified_at')->whereNull('passed_over_at')->whereRaw('(asked_month IS NULL OR asked_month < ?)', [$month->toDateString()]))
            ->select('id')->chunkById(self::AT_ONCE, static function ($codes) use ($pay, $month): void {
                foreach ($codes as $code) {
                    try {
                        while ($pay->handle((string) $code->getKey(), $month)) {
                        }
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
    }
}
