<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The one way from an id in an address to a video (plan-WP-23 "Routes"): who may not have it finds nothing, and that is asked
 * before the version, the input and the state, so that no answer tells a stranger that the video exists.
 *
 *   DB::transaction(function () use ($user, $id, $version): void {
 *       $video = $this->rows->lock($user, $id, 'changeOwn', $version);   // 404, then 409 or 412
 *       VideoStates::assertChangeable($video);                          // 409
 *       ...
 *   }, 2);
 */
final class VideoRows
{
    public function __construct(private readonly OwnDoctor $doctors) {}

    /**
     * The doctor this login is, while approved or suspended.
     *
     * @throws ModelNotFoundException 404
     */
    public function doctorId(User $user): string
    {
        $doctor = $this->doctors->get($user);

        return OwnDoctor::isPractising($doctor) ? $doctor->id : throw self::nothing();
    }

    /**
     * The same for a new video, an upload, a change and "send": not while suspended. Ask it before lock(..., 'changeOwn'), which is
     * a 404 for a suspended doctor and says nothing.
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 403 `doctor_suspended`
     */
    public function assertMayPublish(User $user): string
    {
        $id = $this->doctorId($user);
        if ($this->doctors->get($user)->status !== DoctorStatus::Approved->value) {
            throw VideoProblem::of('doctor_suspended');
        }

        return $id;
    }

    /**
     * @param  string  $ability  one of HealthVideoPolicy::ABILITIES
     *
     * @throws ModelNotFoundException 404
     */
    public function find(User $user, string $id, string $ability): HealthVideo
    {
        $video = Str::isUuid($id) ? HealthVideo::query()->find(strtolower($id)) : null;

        return $video !== null && Gate::forUser($user)->allows($ability, $video) ? $video : throw self::nothing();
    }

    /**
     * For a save from a page: locks the row, refuses an old page, and gives the video as it is now.
     *
     * @param  string|null  $version  what the page sent back
     *
     * @throws ModelNotFoundException 404
     * @throws StaleWrite 409 `stale_write`, or 412 when it came as If-Match
     */
    public function lock(User $user, string $id, string $ability, ?string $version): HealthVideo
    {
        $video = $this->find($user, $id, $ability);
        ETag::check('health_videos', $video->id, $version);

        return $this->find($user, $id, $ability);
    }

    /**
     * For a button whose meaning does not depend on what the page showed (take back, take off).
     *
     * @throws ModelNotFoundException 404
     */
    public function lockWithoutVersion(User $user, string $id, string $ability): HealthVideo
    {
        $video = $this->find($user, $id, $ability);
        HealthVideo::query()->whereKey($video->id)->lockForUpdate()->first();

        return $this->find($user, $id, $ability);
    }

    /** @return ModelNotFoundException<HealthVideo> */
    private static function nothing(): ModelNotFoundException
    {
        /** @var ModelNotFoundException<HealthVideo> $nothing */
        $nothing = (new ModelNotFoundException)->setModel(HealthVideo::class);

        return $nothing;
    }
}
