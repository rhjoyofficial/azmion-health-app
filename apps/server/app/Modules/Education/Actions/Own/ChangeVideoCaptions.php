<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Support\Subtitles;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoSide;

/** The subtitles of a video (plan-WP-23 decision 24): never the file that was sent, always one written anew. */
final class ChangeVideoCaptions
{
    public function __construct(private readonly StoreForVideo $file, private readonly FileStore $files) {}

    /**
     * @throws VideoProblem 413 `captions_too_large`, 422 `captions_unreadable`, and what a change of the video refuses
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $user, VideoSide $side, string $videoId, string $bytes, ?string $version): void
    {
        $this->file->handle($user, $side, $videoId, $version, 'caption_file_id', 'video.captions_changed', fn (): string => $this->files
            ->storeGenerated(ObjectPath::healthVideoCaptions(strtolower($videoId)), Subtitles::rewrite($bytes), Subtitles::MIME, createdBy: $user->id)->id,
            fn (string $id): array => [$id]);
    }
}
