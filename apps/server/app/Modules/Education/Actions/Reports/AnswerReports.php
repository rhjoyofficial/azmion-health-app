<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Reports;

use App\Core\Audit\AuditLogger;
use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Actions\Staff\UnpublishVideo;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use App\Modules\Education\Support\KnownFilm;
use App\Modules\Education\Support\ShownPerson;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** One answer for all open reports of a video, and the video comes off in the same step when staff say so (plan-WP-23 decision 23). */
final class AnswerReports
{
    public function __construct(
        private readonly VideoRows $rows,
        private readonly DoctorIdentityCheck $identity,
        private readonly UnpublishVideo $unpublish,
        private readonly ShownPerson $shown,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $reason  why it comes off: the doctor reads it; null: the reports are dismissed
     * @param  string|null  $version  version() as the page got it
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 403 `own_video`, 409 `already_decided`
     * @throws StaleWrite 409: another report came, or the state or the film changed, since the page was read
     */
    public function handle(User $staff, string $videoId, ?string $reason, bool $isPersonShown, ?string $version): void
    {
        DB::transaction(function () use ($staff, $videoId, $reason, $isPersonShown, $version): void {
            $video = $this->rows->lockWithoutVersion($staff, $videoId, 'moderate');
            if ($video->doctor_id !== null && $this->identity->isSelf($staff, $video->doctor_id)) {
                throw VideoProblem::of('own_video');
            }
            $open = HealthVideoReport::query()->where('video_id', $video->id)->where('status', 'open');
            $count = (clone $open)->count();
            if ($count === 0) {
                throw VideoProblem::of('already_decided');
            }
            if (! ETag::matches($version, self::version($video, (clone $open)->pluck('id')->all()))) {
                throw new StaleWrite;
            }

            if ($reason !== null) {
                $this->against($staff, $video, $reason, $isPersonShown);
            }

            $status = $reason === null ? 'dismissed' : 'actioned';
            $open->update(['status' => $status, 'handled_by' => $staff->id, 'handled_at' => $this->clock->now(), 'action_note' => $reason]);
            $this->audit->audit('video.reports_answered', $video, ['reports' => 'open'], ['reports' => $status, 'count' => $count]);
        }, 2);
    }

    /**
     * The office agrees with the reports. The reported film is remembered whatever became of the video: its doctor may have been faster and
     * taken it off, or put another film in. The film that came after it is judged by nobody here, unless it is what comes off now.
     */
    private function against(User $staff, HealthVideo $video, string $reason, bool $isPersonShown): void
    {
        KnownFilm::remember($video, KnownFilm::reported($video), $this->clock->now());

        if ($video->status === 'published') {
            // This one tells the doctor by itself.
            $this->unpublish->handle($staff, $video->id, $reason, $isPersonShown);

            return;
        }
        if ($isPersonShown && ShownPerson::mayBeSaidOf($video)) {
            $this->shown->mark($video, $reason);
        }
        VideoNotices::toDoctor($video, VideoNotices::TAKEN_OFF);
    }

    /**
     * What the page showed: these reports, in this state, about this film.
     *
     * @param  array<array-key, mixed>  $openIds  every open report of the video
     */
    public static function version(HealthVideo $video, array $openIds): string
    {
        return ETag::ofSet('health_video_reports', [...array_map(fn (mixed $id): string => (string) $id, $openIds), "state:{$video->status}", 'film:'.($video->source_file_id ?? 'none')]);
    }
}
