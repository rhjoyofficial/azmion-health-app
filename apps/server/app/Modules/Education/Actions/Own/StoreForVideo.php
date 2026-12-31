<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Support\ChangeableVideo;
use App\Modules\Education\Support\VideoFiles;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoSide;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Puts a new small file (cover or subtitles) on a video. The file is stored first, outside the transaction, because the store may be
 * slow and the row must not be locked meanwhile; then the video is asked again under its lock. When it says no, the new file goes;
 * when it says yes, the old one goes after the commit.
 *
 * Killed between the two, the video is as it was and the new file belongs to nothing.
 */
final class StoreForVideo
{
    public function __construct(
        private readonly ChangeableVideo $videos,
        private readonly VideoFiles $files,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  'cover_file_id'|'caption_file_id'  $column
     * @param  Closure(): string  $store  stores the file and gives its id
     * @param  Closure(string): list<string>  $all  every file that goes with this one
     *
     * @throws VideoProblem what $store or the state of the video refuses
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $user, VideoSide $side, string $videoId, ?string $version, string $column, string $action, Closure $store, Closure $all): void
    {
        $this->videos->preflight($user, $side, $videoId, $version);
        $new = $store();

        try {
            DB::transaction(function () use ($user, $side, $videoId, $version, $column, $action, $new, $all): void {
                $video = $this->videos->lock($user, $side, $videoId, $version);
                $old = $video->getAttribute($column);
                $video->update([$column => $new]);
                $this->audit->audit($action, $video, [$column => $old], [$column => $new]);
                // The picture out of the film stays: the way back to it is kept open.
                if (is_string($old) && $old !== $video->film_cover_file_id) {
                    $this->files->deleteAfterCommit($all($old), 'replaced');
                }
            }, 2);
        } catch (Throwable $refused) {
            $this->files->deleteAfterCommit($all($new), 'not_used');

            throw $refused;
        }
    }
}
