<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Staff;

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\VideoDeletion;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Staff delete a company video that was never published (plan-WP-23 decision 35). Not while its film waits or is being cut: such a
 * video becomes public by itself, so whoever is unsure takes it off instead.
 */
final class DeleteCompanyVideo
{
    public function __construct(private readonly VideoRows $rows, private readonly VideoDeletion $deletion) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_was_published`, `video_state_changed`
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $staff, string $videoId, ?string $version): void
    {
        DB::transaction(function () use ($staff, $videoId, $version): void {
            $video = $this->rows->lock($staff, $videoId, 'changeCompany', $version);
            if ($video->published_at !== null) {
                throw VideoProblem::of('video_was_published');
            }

            $this->deletion->remove($video, HealthVideoRun::UNFINISHED);
        }, 2);
    }
}
