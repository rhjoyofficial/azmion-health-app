<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The doctor's yes or no to the public website (plan-WP-23 decision 17), in every state of the video. A no takes the video off the
 * website in the same statement. A suspended doctor may say no. Nothing else writes `public_allowed`.
 */
final class AllowWebsite
{
    public function __construct(private readonly VideoRows $rows, private readonly AuditLogger $audit) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 403 `doctor_suspended`: a yes
     */
    public function handle(User $doctor, string $videoId, bool $isAllowed): void
    {
        DB::transaction(function () use ($doctor, $videoId, $isAllowed): void {
            if ($isAllowed) {
                $this->rows->assertMayPublish($doctor);
            }
            $video = $this->rows->lockWithoutVersion($doctor, $videoId, 'viewOwn');
            if ($video->public_allowed === $isAllowed) {
                return;
            }

            // The query builder leaves `updated_at` alone: a yes or a no makes no open page old, also not that of a reviewer.
            HealthVideo::query()->toBase()->where('id', $video->id)->update(['public_allowed' => $isAllowed, ...($isAllowed ? [] : ['is_public' => false])]);
            $this->audit->audit($isAllowed ? 'video.website_allowed' : 'video.website_refused', $video,
                ['public_allowed' => ! $isAllowed], ['public_allowed' => $isAllowed]);
        }, 2);
    }
}
