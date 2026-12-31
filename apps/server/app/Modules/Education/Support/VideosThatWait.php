<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Ui\WaitingWork;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use Illuminate\Database\Eloquent\Builder;

/** The videos of doctors that wait for approval: the number in the menu, and the same one on the page of the library. */
final class VideosThatWait implements WaitingWork
{
    /** @return Builder<HealthVideo> */
    public static function query(): Builder
    {
        return HealthVideo::query()->where('status', 'in_review');
    }

    public function waitingFor(User $staff): array
    {
        if (! $staff->can(VideoKeys::DECIDE)) {
            return [];
        }
        $reported = $staff->can(VideoKeys::MODERATE)
            ? HealthVideoReport::query()->where('status', 'open')->distinct()->count('video_id') : 0;

        return ['video-reviews' => self::query()->count(), ...($reported > 0 ? ['video-reports' => $reported] : [])];
    }
}
