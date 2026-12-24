<?php

declare(strict_types=1);

namespace App\Modules\Education\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\VideoKeys;
use Illuminate\Auth\Access\Response;

/**
 * Which video a person may do what with (plan-WP-23 "Routes"). A route asks its key; this asks about the one video, and every no is
 * a 404. The state of the video is not asked here: that is a refusal with words (VideoStates). Lists filter in their query.
 *
 * A content editor holds the key to moderate, but only for company videos (S* in the permission matrix). What tells them from the
 * medical lead is the key for deciding about doctors' videos: whoever has both may take a doctor's video off.
 */
final class HealthVideoPolicy extends BasePolicy
{
    public const array ABILITIES = ['viewOwn', 'changeOwn', 'view', 'changeCompany', 'moderate', 'decide', 'watch'];

    public function __construct(private readonly OwnDoctor $doctors) {}

    /** See the own video, take it back, take it off, take the yes for the website back. Also while suspended. */
    public function viewOwn(User $user, HealthVideo $video): Response
    {
        $doctor = $video->doctor_id === null ? null : $this->doctors->of($user);

        return $this->when($doctor !== null && $doctor->id === $video->doctor_id && OwnDoctor::isPractising($doctor) && $user->can(VideoKeys::MANAGE_OWN));
    }

    /** Upload, change, send. Not while suspended: VideoRows::assertMayPublish() says so with words. */
    public function changeOwn(User $user, HealthVideo $video): Response
    {
        return $this->when($this->viewOwn($user, $video)->allowed() && $this->doctors->of($user)?->status === 'approved');
    }

    public function view(User $user, HealthVideo $video): Response
    {
        return $this->when(DoctorRows::staffHolds($user, VideoKeys::READ_REPORTS));
    }

    public function changeCompany(User $user, HealthVideo $video): Response
    {
        return $this->when(self::isCompany($video) && DoctorRows::staffHolds($user, VideoKeys::UPLOAD_COMPANY));
    }

    /** Take off, publish again, try a run again, give it up. */
    public function moderate(User $user, HealthVideo $video): Response
    {
        return $this->when(DoctorRows::staffHolds($user, VideoKeys::MODERATE)
            && (self::isCompany($video) || DoctorRows::staffHolds($user, VideoKeys::DECIDE)));
    }

    /** Approve or send back. Not about oneself: the Action asks DoctorIdentityCheck, and answers with words. */
    public function decide(User $user, HealthVideo $video): Response
    {
        return $this->when(! self::isCompany($video) && DoctorRows::staffHolds($user, VideoKeys::DECIDE));
    }

    /** The two versions, on the pages of the staff. */
    public function watch(User $user, HealthVideo $video): Response
    {
        return $this->when(DoctorRows::staffHolds($user, self::isCompany($video) ? VideoKeys::UPLOAD_COMPANY : VideoKeys::DECIDE));
    }

    private static function isCompany(HealthVideo $video): bool
    {
        return $video->publisher_type === 'company';
    }

    private function when(bool $allowed): Response
    {
        return $allowed ? Response::allow() : $this->notFound();
    }
}
