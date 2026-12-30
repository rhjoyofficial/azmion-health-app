<?php

declare(strict_types=1);

namespace App\Modules\Support\Jobs;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Support\Support\ReviewDesk;
use App\Modules\Support\Support\StaffWho;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every morning: a review that nobody has decided for seven days is told to the admins (plan-WP-15 decision 36), because waiting is not a way
 * to hide one. Each admin hears it again only when another one has become late since, and never about one where they are a party.
 */
final class LateReviewsJob implements ShouldQueue
{
    use Queueable;

    public const string NOTICE = 'staff.reviews_late';

    public const int DAYS = 7;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Default);
    }

    public function handle(Notifier $notifier, Clock $clock): void
    {
        foreach (StaffWho::hold('ADM') as $admin) {
            $late = ReviewDesk::of($admin)->where('status', 'pending')->where('created_at', '<=', $clock->now()->subDays(self::DAYS));
            $newest = (clone $late)->orderByDesc('created_at')->orderByDesc('id')->value('id');
            if (is_string($newest)) {
                $notifier->notify($admin, self::NOTICE, ['count' => $late->count()], new NotificationLink('review', $newest), once: self::NOTICE.":{$newest}:{$admin->id}");
            }
        }
    }
}
