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
use Illuminate\Support\Facades\DB;

/** "Take the subtitles away". A film in which somebody speaks leaves the public website with them (plan-WP-23 decision 24). */
final class RemoveVideoCaptions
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
            $old = $video->caption_file_id;
            if ($old === null) {
                return;
            }
            $leaves = $video->is_public && $video->has_speech;
            $video->update(['caption_file_id' => null, ...($leaves ? ['is_public' => false] : [])]);
            $this->audit->audit('video.captions_removed', $video, ['caption_file_id' => $old], ['caption_file_id' => null]);
            if ($leaves) {
                $this->audit->audit('video.website_off', $video, ['is_public' => true], ['is_public' => false]);
            }
            $this->files->deleteAfterCommit([$old], 'captions_removed');
        }, 2);
    }
}
