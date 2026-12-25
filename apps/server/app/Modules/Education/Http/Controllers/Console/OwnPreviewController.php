<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Console;

use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Http\Requests\VideoPress;
use App\Modules\Education\Support\FilmPreview;
use App\Modules\Education\Support\VideoSide;
use Symfony\Component\HttpFoundation\Response;

/** The film and the cover of a video as the doctor may see them before everybody does (plan-WP-23 decision 29). The policy is asked every time. */
final class OwnPreviewController
{
    /** GET /console/media/videos/{file}: one piece of a version, for a signed address. */
    public function piece(VideoPress $request, string $file, FilmPreview $preview): Response
    {
        return $preview->piece($request, $request->actor(), VideoSide::Doctor, $file);
    }

    /** GET /console/media/video-covers/{video}/{width}: a copy of the cover. One copy has one address: no leading zero. */
    public function cover(VideoPress $request, string $video, string $width, FilmPreview $preview): Response
    {
        $copy = str_starts_with($width, '0') ? null : StoreVideoCover::copy($video, (int) $width);

        return $preview->small($request, $request->actor(), $video, 'watchOwn', $copy);
    }
}
