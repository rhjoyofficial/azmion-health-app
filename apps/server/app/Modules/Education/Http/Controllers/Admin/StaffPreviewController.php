<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Http\Requests\VideoPress;
use App\Modules\Education\Support\FilmPreview;
use App\Modules\Education\Support\VideoSide;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** The film and the cover of a video as the staff may see them before everybody does (plan-WP-23 decision 29). The policy is asked every time. */
final class StaffPreviewController
{
    /** POST /admin/videos/{video}/play: the two addresses, after a press. */
    public function play(VideoPress $request, string $video, FilmPreview $preview): JsonResponse
    {
        return $preview->play($request->actor(), VideoSide::Company, $video);
    }

    /** GET /admin/media/videos/{file}: one piece of a version, for a signed address. */
    public function piece(VideoPress $request, string $file, FilmPreview $preview): Response
    {
        return $preview->piece($request, $request->actor(), VideoSide::Company, $file);
    }

    /** GET /admin/media/video-covers/{video}/{width}: a copy of the cover. One copy has one address: no leading zero. */
    public function cover(VideoPress $request, string $video, string $width, FilmPreview $preview): Response
    {
        $copy = str_starts_with($width, '0') ? null : StoreVideoCover::copy($video, (int) $width);

        return $preview->small($request, $request->actor(), $video, 'seeCover', $copy);
    }
}
