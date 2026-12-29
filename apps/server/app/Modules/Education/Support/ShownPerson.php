<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoStatement;
use Illuminate\Support\Facades\DB;

/**
 * "A person is shown who may not be shown" (plan-WP-23 decision 31): the tick of the staff when they send a video back or take one
 * off. Call mark() inside the transaction of that answer, after the video has moved to `rejected` or `unpublished`:
 *
 *   $video->update(['status' => 'rejected', ...]);
 *   $this->shownPerson->mark($video);
 *
 * Those two have a reason of their own. Only Actions\Staff\MarkShownPerson, for a video nobody answers now, brings one along.
 *
 * With the commit nobody can play the film any more (HealthVideo::isFilmGone()), and the job that removes its files is sent.
 */
final class ShownPerson
{
    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /**
     * May staff still say it of this video, now that nobody answers it? When it is off, and when its doctor has it back with a film
     * that was sent before: staff saw that film, and one press of the doctor must not close the way. A film that was never sent is
     * the doctor's own. The page asks this for its button and the Action on the locked row; the guard of health_videos holds the
     * same rule.
     */
    public static function mayBeSaidOf(HealthVideo $video): bool
    {
        return $video->person_shown_at === null
            && (in_array($video->status, ['rejected', 'unpublished'], true) || ($video->status === 'ready' && self::wasSent($video)));
    }

    public function mark(HealthVideo $video, ?string $reason = null): void
    {
        $at = $this->clock->now();
        $before = $video->status;
        // A `ready` video goes back in the same statement: the database takes that move only with the mark.
        $after = $before === 'ready' ? 'rejected' : $before;
        $video->update(['status' => $after, 'person_shown_at' => $at, 'person_shown_reason' => $reason]);
        $this->audit->audit('video.person_shown', $video,
            ['status' => $before, 'person_shown_at' => null],
            ['status' => $after, 'person_shown_at' => $at->toIso8601ZuluString('microsecond')]);

        DB::afterCommit(static fn () => RemoveShownFilmsJob::dispatch());
    }

    private static function wasSent(HealthVideo $video): bool
    {
        return HealthVideoStatement::query()->where('video_id', $video->id)->where('source_file_id', $video->source_file_id)->exists();
    }
}
