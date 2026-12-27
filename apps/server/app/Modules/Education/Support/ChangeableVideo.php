<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** The questions before every change of what is in a video, in their order: suspended, whose, which version, which state. */
final class ChangeableVideo
{
    public function __construct(private readonly VideoRows $rows) {}

    /**
     * Inside the transaction that writes.
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 403 `doctor_suspended`; 409 `film_gone`, `video_is_live`, `video_in_review`
     * @throws StaleWrite 409 or 412
     */
    public function lock(User $user, VideoSide $side, string $id, ?string $version): HealthVideo
    {
        $this->assertMayPublish($user, $side);
        $video = $this->rows->lock($user, $id, $side->changes(), $version);
        VideoStates::assertChangeable($video);

        return $video;
    }

    /**
     * The same without a lock, before a file is read and stored: what is refused now leaves no file. It is asked again by lock().
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem
     * @throws StaleWrite 409 or 412
     */
    public function preflight(User $user, VideoSide $side, string $id, ?string $version): HealthVideo
    {
        $this->assertMayPublish($user, $side);
        $video = $this->rows->find($user, $id, $side->changes());
        if (! ETag::matches($version, ETag::forModel($video))) {
            throw new StaleWrite;
        }
        VideoStates::assertChangeable($video);

        return $video;
    }

    /** @throws VideoProblem 403 `doctor_suspended` */
    public function assertMayPublish(User $user, VideoSide $side): void
    {
        if ($side === VideoSide::Doctor) {
            $this->rows->assertMayPublish($user);
        }
    }
}
