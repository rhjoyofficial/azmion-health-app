<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Files\FileRefused;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoSide;

/** An own picture as the cover (plan-WP-23 decision 10). It is drawn anew: no name, place or phone in the file survives. */
final class ChangeVideoCover
{
    public function __construct(private readonly StoreForVideo $file, private readonly StoreVideoCover $cover) {}

    /**
     * @throws VideoProblem 422 `picture_unreadable`, and what a change of the video refuses
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $user, VideoSide $side, string $videoId, string $bytes, ?string $version): void
    {
        $this->file->handle($user, $side, $videoId, $version, 'cover_file_id', 'video.cover_changed', function () use ($videoId, $bytes, $user): string {
            try {
                return $this->cover->handle(strtolower($videoId), $bytes, $user->id)->id;
            } catch (FileRefused) {
                throw VideoProblem::of('picture_unreadable', 'cover');
            }
        }, StoreVideoCover::fileIds(...));
    }
}
