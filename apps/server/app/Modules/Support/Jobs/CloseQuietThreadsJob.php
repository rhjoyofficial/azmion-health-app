<?php

declare(strict_types=1);

namespace App\Modules\Support\Jobs;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Support\Actions\Chat\CloseThread;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every hour: a chat that nobody went on with for `support.auto_close_days` after our answer closes (plan-WP-15 decision 21). */
final class CloseQuietThreadsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 500;

    public int $timeout = 55;

    public function handle(CloseThread $close, SettingsService $settings, Clock $clock): void
    {
        $before = $clock->now()->subDays($settings->int('support.auto_close_days'));
        $quiet = SupportThread::query()->where('status', 'waiting_user')->where('kind', 'chat')->where('last_message_at', '<=', $before)
            ->where(fn ($seen) => $seen->whereNull('urgent_at')->orWhereNotNull('urgent_seen_at'))
            ->orderBy('last_message_at')->limit(self::AT_ONCE)->pluck('id');
        foreach ($quiet as $id) {
            rescue(fn (): bool => $close->quiet((string) $id, $before));
        }
    }
}
