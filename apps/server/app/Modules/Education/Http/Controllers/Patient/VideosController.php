<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Patient;

use App\Core\Ui\UiPreferences;
use App\Modules\Education\Actions\Watch\CompleteVideo;
use App\Modules\Education\Actions\Watch\PlayVideo;
use App\Modules\Education\Actions\Watch\ReadVideos;
use App\Modules\Education\Http\Requests\Watch\WatchedVersionRequest;
use App\Modules\Education\Http\Requests\Watch\WatchListRequest;
use App\Modules\Education\Support\VideoKeys;
use App\Modules\Education\Support\WatchPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as EmptyResponse;
use Inertia\Response;

/** The health videos of a signed-in patient (plan-WP-23 decisions 20 to 22): the list, one video, "play" and "watched to the end". */
final class VideosController
{
    public function __construct(private readonly WatchPages $pages) {}

    public function index(WatchListRequest $request, ReadVideos $videos): Response
    {
        abort_unless($videos->enabled(), 404);

        return AuthPages::render('patient/videos/index', $this->pages->list($request));
    }

    public function show(Request $request, string $video): Response
    {
        return AuthPages::render('patient/videos/show', $this->pages->show($video, UiPreferences::for($request), $request->user()?->can(VideoKeys::REPORT) === true));
    }

    /** POST: the two addresses, kept by nobody, and one view a day. */
    public function play(WatchedVersionRequest $request, string $video, PlayVideo $play): JsonResponse
    {
        $addresses = $play->handle($request->actor(), $video, $request->isLowData(), Surface::PatientWeb, WatchPages::PLAY_ROUTE);

        return new JsonResponse(['standard' => $addresses['standard'], 'lowData' => $addresses['low_data']], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function complete(WatchedVersionRequest $request, string $video, CompleteVideo $complete): EmptyResponse
    {
        $complete->handle($request->actor(), $video, $request->isLowData(), Surface::PatientWeb);

        return new EmptyResponse(status: 204);
    }
}
