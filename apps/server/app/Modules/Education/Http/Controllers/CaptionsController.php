<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers;

use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Modules\Education\Actions\Own\ChangeVideoCaptions;
use App\Modules\Education\Actions\Own\RemoveVideoCaptions;
use App\Modules\Education\Http\Requests\ChangeVideoRequest;
use App\Modules\Education\Http\Requests\VideoCaptionsRequest;
use App\Modules\Education\Http\Requests\VideoPress;
use App\Modules\Education\Support\FilmPreview;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoSide;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/** The subtitles of a video, for its doctor and for the staff (plan-WP-23 decision 24). */
final class CaptionsController
{
    public function store(VideoCaptionsRequest $request, string $video, ChangeVideoCaptions $change): RedirectResponse
    {
        $change->handle($request->actor(), $request->side(), $video, $request->bytes(), ETag::sent($request));

        return redirect()->to($request->side()->to($video), 303);
    }

    public function destroy(ChangeVideoRequest $request, string $video, RemoveVideoCaptions $remove): RedirectResponse
    {
        $remove->handle($request->actor(), $request->side(), $video, ETag::sent($request));

        return redirect()->to($request->side()->to($video), 303);
    }

    /** GET /{console|admin}/media/video-captions/{video}: the file we wrote, for whoever may watch the film. */
    public function show(VideoPress $request, string $video, VideoRows $rows, FilmPreview $preview): Response
    {
        $ability = VideoSide::of($request)->watches();
        $fileId = $rows->find($request->actor(), $video, $ability)->caption_file_id;

        return $preview->small($request, $request->actor(), $video, $ability, $fileId === null ? null : StoredFile::query()->find($fileId));
    }
}
