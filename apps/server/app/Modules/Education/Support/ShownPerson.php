<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;

/**
 * "A person is shown who may not be shown" (plan-WP-23 decision 31): the tick of the staff when they send a video back or take one
 * off. Call mark() inside the transaction of that answer, after the video has moved to `rejected` or `unpublished`:
 *
 *   $video->update(['status' => 'rejected', ...]);
 *   $this->shownPerson->mark($video);
 *
 * Those two have a reason of their own. Only Actions\Staff\MarkShownPerson, for a video that is off already, brings one along.
 *
 * With the commit nobody can play the film any more (HealthVideo::isFilmGone()), and the job that removes its files is sent.
 */
final class ShownPerson
{
    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit) {}

    public function mark(HealthVideo $video, ?string $reason = null): void
    {
        $at = $this->clock->now();
        $video->update(['person_shown_at' => $at, 'person_shown_reason' => $reason]);
        $this->audit->audit('video.person_shown', $video, ['person_shown_at' => null], ['person_shown_at' => $at->toIso8601ZuluString('microsecond')]);

        DB::afterCommit(static fn () => RemoveShownFilmsJob::dispatch());
    }
}
