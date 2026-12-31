<?php

declare(strict_types=1);

namespace App\Modules\Perks\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Perks\Support\TokenPurse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Every night: tokens whose last day is over leave the book. They were of no use since that day, also before this ran. One transaction for a
 * login and the logins by id, so it cannot meet the hourly count in a circle. Nobody is told: a message about ending tokens would press people.
 */
final class EndLotsJob implements ShouldQueue
{
    use Queueable;

    public const int AT_ONCE = 500;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueName::Reports->value);
    }

    public function handle(TokenPurse $purse, Clock $clock): void
    {
        $now = $clock->now();
        $last = null;
        do {
            $people = DB::table('token_lots')->where('remaining', '>', 0)->where('expires_at', '<=', $now)->when($last !== null, static fn ($query) => $query->where('user_id', '>', $last))
                ->distinct()->orderBy('user_id')->limit(self::AT_ONCE)->pluck('user_id');
            foreach ($people as $userId) {
                try {
                    DB::transaction(static fn (): int => $purse->end((string) $userId), 3);
                } catch (Throwable $e) {
                    report($e);
                }
            }
            $last = $people->last();
        } while ($people->count() === self::AT_ONCE);
    }
}
