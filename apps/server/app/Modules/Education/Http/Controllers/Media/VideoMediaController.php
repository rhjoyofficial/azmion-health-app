<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Media;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Actions\Watch\ReadVideos;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The files of a health video for who is signed in, on the website and in the app (plan-WP-23 decisions 19 and 29). ReadVideos is asked at
 * every request, so a film stops at its next piece when its doctor may not be booked any more. Nobody keeps an answer.
 */
final class VideoMediaController
{
    public function __construct(private readonly FileStore $files, private readonly ReadVideos $videos) {}

    /** GET .../media/videos/{file}: one piece, for a signed address. */
    public function piece(Request $request, string $file): Response
    {
        return $this->files->play($request, $file, fn (StoredFile $stored): bool => $this->videos->playable($stored->id));
    }

    /** GET .../media/video-covers/{video}/{width}. One copy has one address: no leading zero. */
    public function cover(Request $request, string $video, string $width): Response
    {
        return $this->small($request, $video, str_starts_with($width, '0') ? null : StoreVideoCover::copy($video, (int) $width));
    }

    /** GET .../media/video-captions/{video} */
    public function captions(Request $request, string $video): Response
    {
        return $this->small($request, $video, $this->videos->captionsOf($video));
    }

    private function small(Request $request, string $video, ?StoredFile $file): Response
    {
        return $this->files->servePrivate($request, $file ?? throw new NotFoundHttpException, fn (): bool => $this->videos->isShown($video));
    }
}
