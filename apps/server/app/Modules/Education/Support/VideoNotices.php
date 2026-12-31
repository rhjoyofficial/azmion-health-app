<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Notify\NotificationLink;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;

/**
 * The notices of the health videos (plan-WP-23 decision 28): in the app, after the commit, general words, and a link that holds the
 * id of the video only. A company video tells nobody: its state stands in the library.
 */
final class VideoNotices
{
    public const string READY = 'doctor.video_ready';

    public const string FAILED = 'doctor.video_failed';

    public const string APPROVED = 'doctor.video_approved';

    public const string SENT_BACK = 'doctor.video_sent_back';

    public const string TAKEN_OFF = 'doctor.video_taken_off';

    public const string WAITING = 'staff.video_waiting';

    public const string REPORTED = 'staff.video_reported';

    /** One of READY, FAILED, APPROVED, SENT_BACK, TAKEN_OFF to the doctor of the video. */
    public static function toDoctor(HealthVideo $video, string $template): void
    {
        if ($video->publisher_type === 'doctor') {
            DoctorNotices::sendAfterCommit($video->uploaded_by, $template, [], self::link($video));
        }
    }

    /** "A video waits for approval", to every active staff login that may decide. */
    public static function toReviewers(HealthVideo $video): void
    {
        self::toStaff($video, self::WAITING, VideoKeys::DECIDE);
    }

    /** "Somebody reported a video", to who may answer it (HealthVideoPolicy::moderate) and is not its doctor. Never why, and never who. */
    public static function toModerators(HealthVideo $video): void
    {
        self::toStaff($video, self::REPORTED, VideoKeys::MODERATE, ...($video->publisher_type === 'company' ? [] : [VideoKeys::DECIDE]));
    }

    private static function toStaff(HealthVideo $video, string $template, string $key, string ...$more): void
    {
        $holders = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->where(function ($all) use ($key, $more): void {
                foreach ([$key, ...$more] as $one) {
                    $all->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                        ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
                        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                        ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', $one));
                }
            })
            ->orderBy('u.id')->pluck('u.id');
        $identity = app(DoctorIdentityCheck::class);

        foreach ($holders as $id) {
            if ($template === self::REPORTED && $video->doctor_id !== null && $identity->isSelf(User::query()->findOrFail((string) $id), $video->doctor_id)) {
                continue;
            }
            DoctorNotices::sendAfterCommit((string) $id, $template, [], self::link($video));
        }
    }

    private static function link(HealthVideo $video): NotificationLink
    {
        return new NotificationLink('health_video', $video->id);
    }
}
