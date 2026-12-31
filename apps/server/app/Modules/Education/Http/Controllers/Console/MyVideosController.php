<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Console;

use App\Core\Http\ETag;
use App\Modules\Education\Actions\Own\AllowWebsite;
use App\Modules\Education\Actions\Own\ChangeVideoCover;
use App\Modules\Education\Actions\Own\ChooseAnotherFilm;
use App\Modules\Education\Actions\Own\CreateVideo;
use App\Modules\Education\Actions\Own\DeleteOwnVideo;
use App\Modules\Education\Actions\Own\ResetVideoCover;
use App\Modules\Education\Actions\Own\SaveVideoText;
use App\Modules\Education\Actions\Own\SubmitVideo;
use App\Modules\Education\Actions\Own\TakeBackVideo;
use App\Modules\Education\Actions\Own\WithdrawVideo;
use App\Modules\Education\Http\Requests\ChangeVideoRequest;
use App\Modules\Education\Http\Requests\Own\AllowWebsiteRequest;
use App\Modules\Education\Http\Requests\Own\SubmitVideoRequest;
use App\Modules\Education\Http\Requests\Own\WithdrawVideoRequest;
use App\Modules\Education\Http\Requests\VideoCoverRequest;
use App\Modules\Education\Http\Requests\VideoPress;
use App\Modules\Education\Http\Requests\VideoTextRequest;
use App\Modules\Education\Support\FilmPreview;
use App\Modules\Education\Support\MyVideoPages;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoSide;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response as EmptyResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The own videos of a doctor (plan-WP-23 decisions 12 to 18). Who may what is asked by VideoRows, in the form and again in the Action. */
final class MyVideosController
{
    public function index(VideoPress $request, MyVideoPages $pages): Response
    {
        return Inertia::render('console/videos/index', $pages->index($request, $request->actor()));
    }

    public function show(VideoPress $request, string $video, VideoRows $rows, MyVideoPages $pages): Response
    {
        return Inertia::render('console/videos/edit', $pages->show($rows->find($request->actor(), $video, 'viewOwn'), $request->actor()));
    }

    public function store(VideoTextRequest $request, CreateVideo $create): RedirectResponse
    {
        return self::page($create->handle($request->actor(), VideoSide::Doctor, $request->values())->id);
    }

    public function update(VideoTextRequest $request, string $video, SaveVideoText $save): RedirectResponse
    {
        $save->handle($request->actor(), VideoSide::Doctor, $video, $request->values(), ETag::sent($request));

        return self::page($video);
    }

    public function destroy(ChangeVideoRequest $request, string $video, DeleteOwnVideo $delete): RedirectResponse
    {
        $delete->handle($request->actor(), $video, ETag::sent($request));

        return redirect()->to(VideoSide::Doctor->list(), 303);
    }

    public function anotherFilm(ChangeVideoRequest $request, string $video, ChooseAnotherFilm $another): RedirectResponse
    {
        $another->handle($request->actor(), VideoSide::Doctor, $video, ETag::sent($request));

        return self::page($video);
    }

    public function filmCover(ChangeVideoRequest $request, string $video, ResetVideoCover $reset): RedirectResponse
    {
        $reset->handle($request->actor(), VideoSide::Doctor, $video, ETag::sent($request));

        return self::page($video);
    }

    public function cover(VideoCoverRequest $request, string $video, ChangeVideoCover $change): RedirectResponse
    {
        $change->handle($request->actor(), VideoSide::Doctor, $video, $request->bytes(), ETag::sent($request));

        return self::page($video);
    }

    /** No page: the switch asks beside every other write of the page, so neither of them ends the other. */
    public function publicAllowed(AllowWebsiteRequest $request, string $video, AllowWebsite $allow): EmptyResponse
    {
        $allow->handle($request->actor(), $video, $request->boolean('allowed'));

        return response()->noContent();
    }

    /** For a switch whose answer got lost. JSON: a page that is loaded in a bad moment would throw away what was typed. */
    public function whatIsAllowed(VideoPress $request, string $video, VideoRows $rows): JsonResponse
    {
        return response()->json(['allowed' => $rows->find($request->actor(), $video, 'viewOwn')->public_allowed]);
    }

    public function play(VideoPress $request, string $video, FilmPreview $preview): JsonResponse
    {
        return $preview->play($request->actor(), VideoSide::Doctor, $video);
    }

    public function submit(SubmitVideoRequest $request, string $video, SubmitVideo $submit): RedirectResponse
    {
        $submit->handle($request->actor(), $video, $request->promises(), (string) $request->text('wording_version'), ETag::sent($request));

        return self::page($video);
    }

    public function takeBack(VideoPress $request, string $video, TakeBackVideo $takeBack): RedirectResponse
    {
        $takeBack->handle($request->actor(), $video);

        return self::page($video);
    }

    public function withdraw(WithdrawVideoRequest $request, string $video, WithdrawVideo $withdraw): RedirectResponse
    {
        $withdraw->handle($request->actor(), $video, (string) $request->text('reason'));

        return self::page($video);
    }

    private static function page(string $video): RedirectResponse
    {
        return redirect()->to(VideoSide::Doctor->to($video), 303);
    }
}
