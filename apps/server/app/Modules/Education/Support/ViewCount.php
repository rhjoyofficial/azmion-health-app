<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Crypto\WatchMac;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Education\Models\HealthVideoEvent;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\Cache;

/**
 * Writes that a video was watched, once a day for each person (plan-WP-23 decisions 21 and 22). The row says which video, which version and
 * which app, and never who: the database refuses a person there (migration 023110). Whether it was this person already today is asked of
 * the cache, under a code that ends at midnight in Dhaka. A cache that was lost counts a view twice, and that is fine.
 */
final class ViewCount
{
    public const string KEY = 'health-video-watch:';

    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  'play'|'complete'  $event
     * @param  Surface::PatientWeb|Surface::PatientApp  $surface
     */
    public function note(User $user, string $videoId, string $event, bool $isLowData, Surface $surface): void
    {
        $now = $this->clock->now();
        $code = WatchMac::of($event, $user->id, $videoId, DhakaTime::date($now));
        if (! Cache::add(self::KEY.$code, 1, max(1, (int) $now->diffInSeconds(DhakaTime::dayEnd($now))))) {
            return;
        }

        HealthVideoEvent::query()->create([
            'video_id' => strtolower($videoId), 'event' => $event, 'low_data' => $isLowData, 'surface' => $surface->value, 'occurred_at' => $now,
        ]);
    }
}
