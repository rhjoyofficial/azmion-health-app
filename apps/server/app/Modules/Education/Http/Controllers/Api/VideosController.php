<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Api;

use App\Core\Ui\UiPreferences;
use App\Modules\Education\Actions\Watch\CompleteVideo;
use App\Modules\Education\Actions\Watch\PlayVideo;
use App\Modules\Education\Actions\Watch\ReadVideos;
use App\Modules\Education\Http\Requests\Watch\WatchedEventRequest;
use App\Modules\Education\Http\Requests\Watch\WatchedVersionRequest;
use App\Modules\Education\Http\Requests\Watch\WatchListRequest;
use App\Modules\Education\Support\WatchAnswers;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The health videos for the patient app (spec/05 M16). */
final class VideosController
{
    public function __construct(private readonly WatchAnswers $answers) {}

    /** The topics that have a video in this language. */
    public function topics(WatchListRequest $request, ReadVideos $videos): JsonResponse
    {
        abort_unless($videos->enabled(), 404);

        return new JsonResponse(['data' => $videos->topics($request->language())]);
    }

    public function index(WatchListRequest $request, ReadVideos $videos): JsonResponse
    {
        abort_unless($videos->enabled(), 404);

        return new JsonResponse($this->answers->list($request));
    }

    public function show(Request $request, string $video): JsonResponse
    {
        return new JsonResponse(['data' => $this->answers->show($video, UiPreferences::for($request))]);
    }

    /** The two addresses, kept by nobody, and one view a day. */
    public function stream(WatchedVersionRequest $request, string $video, PlayVideo $play): JsonResponse
    {
        $isLowData = $request->isLowData();
        $addresses = $play->handle($request->actor(), $video, $isLowData, Surface::PatientApp, WatchAnswers::PLAY_ROUTE);

        return new JsonResponse(['data' => ['quality' => $isLowData ? 'low_data' : 'standard', ...$addresses]], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function event(WatchedEventRequest $request, string $video, CompleteVideo $complete): Response
    {
        $complete->handle($request->actor(), $video, $request->isLowData(), Surface::PatientApp);

        return new Response(status: 204);
    }
}
