<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Core\Audit\AuditTrailReader;
use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Core\Ui\RecordHistoryPage;
use App\Modules\Education\Actions\Own\ChangeVideoCover;
use App\Modules\Education\Actions\Own\ChooseAnotherFilm;
use App\Modules\Education\Actions\Own\CreateVideo;
use App\Modules\Education\Actions\Own\ResetVideoCover;
use App\Modules\Education\Actions\Own\SaveVideoText;
use App\Modules\Education\Actions\Staff\DeleteCompanyVideo;
use App\Modules\Education\Actions\Staff\PublishAgain;
use App\Modules\Education\Actions\Staff\UnpublishVideo;
use App\Modules\Education\Http\Requests\Admin\UnpublishVideoRequest;
use App\Modules\Education\Http\Requests\ChangeVideoRequest;
use App\Modules\Education\Http\Requests\VideoCoverRequest;
use App\Modules\Education\Http\Requests\VideoPress;
use App\Modules\Education\Http\Requests\VideoTextRequest;
use App\Modules\Education\Support\LibraryPages;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoSide;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The library of the staff: every video as far as its reader may see it, and the videos of the company (plan-WP-23 "Routes", Staff). */
final class VideoLibraryController
{
    public function index(VideoPress $request, LibraryPages $pages): Response
    {
        return Inertia::render('admin/videos/index', $pages->index($request, $request->actor()));
    }

    public function show(VideoPress $request, string $video, VideoRows $rows, LibraryPages $pages): Response
    {
        return Inertia::render('admin/videos/show', $pages->show($rows->find($request->actor(), $video, 'view'), $request->actor()));
    }

    /** The audit trail names who judged, so it has a right of its own (decision 32). */
    public function history(VideoPress $request, string $video, VideoRows $rows, AuditTrailReader $trail): Response
    {
        $record = $rows->find($request->actor(), $video, 'readHistory');

        return RecordHistoryPage::render('video', $record->title, $trail->forModel($record, ListQuery::from($request)), "/admin/videos/{$record->id}");
    }

    public function store(VideoTextRequest $request, CreateVideo $create): RedirectResponse
    {
        return self::page($create->handle($request->actor(), VideoSide::Company, $request->values())->id);
    }

    public function update(VideoTextRequest $request, string $video, SaveVideoText $save): RedirectResponse
    {
        $save->handle($request->actor(), VideoSide::Company, $video, $request->values(), ETag::sent($request));

        return self::page($video);
    }

    public function destroy(ChangeVideoRequest $request, string $video, DeleteCompanyVideo $delete): RedirectResponse
    {
        $delete->handle($request->actor(), $video, ETag::sent($request));

        return redirect()->to(VideoSide::Company->list(), 303);
    }

    public function anotherFilm(ChangeVideoRequest $request, string $video, ChooseAnotherFilm $another): RedirectResponse
    {
        $another->handle($request->actor(), VideoSide::Company, $video, ETag::sent($request));

        return self::page($video);
    }

    public function filmCover(ChangeVideoRequest $request, string $video, ResetVideoCover $reset): RedirectResponse
    {
        $reset->handle($request->actor(), VideoSide::Company, $video, ETag::sent($request));

        return self::page($video);
    }

    public function cover(VideoCoverRequest $request, string $video, ChangeVideoCover $change): RedirectResponse
    {
        $change->handle($request->actor(), VideoSide::Company, $video, $request->bytes(), ETag::sent($request));

        return self::page($video);
    }

    public function unpublish(UnpublishVideoRequest $request, string $video, UnpublishVideo $unpublish): RedirectResponse
    {
        $unpublish->handle($request->actor(), $video, (string) $request->text('reason'), $request->boolean('person_shown'));

        return self::page($video);
    }

    public function publishAgain(VideoPress $request, string $video, PublishAgain $publish): RedirectResponse
    {
        $publish->handle($request->actor(), $video);

        return self::page($video);
    }

    private static function page(string $video): RedirectResponse
    {
        return redirect()->to(VideoSide::Company->to($video), 303);
    }
}
