<?php

declare(strict_types=1);

namespace App\Modules\Perks\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Perks\Actions\CountPerks;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Support\PerkNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Every hour: finished consults whose days are over count (plan-WP-14 decision 6). One notice a day for a login. */
final class CountPerksJob implements ShouldQueue
{
    use Queueable;

    public const int AT_ONCE = 500;

    public int $timeout = 300;

    public function __construct()
    {
        // With the other long runs: the default queue hands a job out again after 90 seconds.
        $this->onQueue(QueueName::Reports->value);
    }

    public function handle(CountPerks $count, PerkNotices $notices, Clock $clock): void
    {
        $now = $clock->now();
        $got = [];
        $last = null;
        do {
            // Behind the last one: a row that fails stays due.
            $due = PerkCredit::query()->where('state', 'waiting')->where('ready_at', '<=', $now)
                ->when($last !== null, static fn ($query) => $query->whereRaw('(ready_at, id) > (?::timestamptz, ?::uuid)', [$last?->ready_at->format('Y-m-d H:i:s.uP'), $last?->id]))
                ->orderBy('ready_at')->orderBy('id')->limit(self::AT_ONCE)->get(['id', 'ready_at']);
            foreach ($due as $credit) {
                try {
                    $userId = $count->handle($credit->id);
                    if ($userId !== null) {
                        $got[$userId] = true;
                    }
                } catch (Throwable $e) {
                    // One that fails does not keep the tokens of the others.
                    report($e);
                }
            }
            $last = $due->last();
        } while ($due->count() === self::AT_ONCE);

        foreach (array_keys($got) as $userId) {
            $notices->tell((string) $userId, PerkNotices::TOKENS_ARRIVED, DhakaTime::date($now));
        }
    }
}
