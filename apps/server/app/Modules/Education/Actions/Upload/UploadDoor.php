<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Upload;

use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Who may bring the film of a video: its doctor (`changeOwn`), or staff for a company video (`changeCompany`). Asked at every piece. */
final class UploadDoor
{
    public const string DOCTOR = 'changeOwn';

    public const string STAFF = 'changeCompany';

    public function __construct(private readonly VideoRows $rows) {}

    /**
     * @throws VideoProblem 403 `doctor_suspended`
     * @throws ModelNotFoundException 404
     */
    public function video(User $user, string $videoId, string $ability): HealthVideo
    {
        if ($ability === self::DOCTOR) {
            $this->rows->assertMayPublish($user);
        }

        return $this->rows->find($user, $videoId, $ability);
    }

    /**
     * The video as it is now, held until the end of the transaction. An UPDATE that changes nothing and no lock-only read: at
     * REPEATABLE READ the second of two requests then fails and is tried again with fresh eyes, instead of deciding on old rows.
     *
     * @throws VideoProblem 403 `doctor_suspended`
     * @throws ModelNotFoundException 404
     */
    public function lock(User $user, string $videoId, string $ability): HealthVideo
    {
        $video = $this->video($user, $videoId, $ability);
        DB::update('UPDATE health_videos SET updated_at = updated_at WHERE id = ?', [$video->id]);

        return $this->video($user, $videoId, $ability);
    }
}
