<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Support\ChangeableVideo;
use App\Modules\Education\Support\VideoFiles;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoSide;
use Illuminate\Support\Facades\DB;

/** Back to the picture out of the film; the own cover goes with its copies. */
final class ResetVideoCover
{
    public function __construct(private readonly ChangeableVideo $videos, private readonly VideoFiles $files, private readonly AuditLogger $audit) {}

    /**
     * @throws VideoProblem what a change of the video refuses
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $user, VideoSide $side, string $videoId, ?string $version): void
    {
        DB::transaction(function () use ($user, $side, $videoId, $version): void {
            $video = $this->videos->lock($user, $side, $videoId, $version);
            [$own, $film] = [$video->cover_file_id, $video->film_cover_file_id];
            if ($film === null || $own === $film) {
                return;
            }
            $video->update(['cover_file_id' => $film]);
            $this->audit->audit('video.cover_reset', $video, ['cover_file_id' => $own], ['cover_file_id' => $film]);
            $this->files->deleteAfterCommit($own === null ? [] : StoreVideoCover::fileIds($own), 'replaced');
        }, 2);
    }
}
