<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;

/** How many videos one person has that were not sent yet (plan-WP-23 decision 4): the disk holds their films. */
final class UnfinishedVideos
{
    public function __construct(private readonly SettingsService $settings) {}

    public function of(string $userId): int
    {
        return HealthVideo::query()->where('uploaded_by', $userId)->whereIn('status', VideoStates::UNFINISHED)->count();
    }

    public function max(): int
    {
        return $this->settings->int('videos.unfinished_per_person');
    }

    /**
     * Inside the transaction that adds one. The row of the person is written without a change, so two tabs count one after the
     * other, also at REPEATABLE READ, where a lock that only reads would let the second one count the old rows.
     *
     * @throws VideoProblem 409 `too_many_unfinished`
     */
    public function assertRoom(string $userId, VideoSide $side): void
    {
        DB::update('UPDATE users SET updated_at = updated_at WHERE id = ?::uuid', [$userId]);
        if ($this->of($userId) >= $this->max()) {
            throw VideoProblem::tooManyUnfinished($side);
        }
    }
}
