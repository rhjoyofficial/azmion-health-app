<?php

declare(strict_types=1);

namespace App\Modules\Support\Messages;

use App\Core\Notify\Contracts\StillTrue;
use App\Modules\Support\Models\SupportThread;
use Carbon\CarbonImmutable;

/** "We have answered" is true until the person has written again (plan-WP-15 decision 13): then they have read it, and no SMS is needed. */
final class ThreadStillSays implements StillTrue
{
    public const string ANSWERED = 'support.answered';

    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        return SupportThread::query()->whereKey($id)->where('last_side', 'staff')->exists();
    }
}
