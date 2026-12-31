<?php

declare(strict_types=1);

namespace App\Modules\Perks\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Perks\Actions\RecountLoyalty;
use App\Modules\Perks\Models\LoyaltyStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Every night: consults leave the window, and the office switches steps on and off. Whoever has nothing in the window and no step is left out. */
final class RecountLoyaltyJob implements ShouldQueue
{
    use Queueable;

    public const int AT_ONCE = 500;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueName::Reports->value);
    }

    public function handle(RecountLoyalty $recount): void
    {
        LoyaltyStatus::query()->where(static fn ($query) => $query->where('paid_consults_window', '>', 0)->orWhereNotNull('tier_id'))->select(['id', 'user_id'])
            ->chunkById(self::AT_ONCE, static function ($rows) use ($recount): void {
                foreach ($rows as $row) {
                    try {
                        $recount->handle($row->user_id);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
    }
}
