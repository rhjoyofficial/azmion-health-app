<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Modules\Education\Actions\Reports\AnswerReports;
use App\Modules\Education\Http\Requests\Admin\AnswerReportsRequest;
use App\Modules\Education\Http\Requests\VideoPress;
use App\Modules\Education\Support\ReportsPage;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The reports about videos, for the staff (plan-WP-23 decision 23). */
final class VideoReportsController
{
    public function index(VideoPress $request, ReportsPage $page): Response
    {
        return Inertia::render('admin/videos/reports', $page->props($request, $request->actor()));
    }

    public function answer(AnswerReportsRequest $request, string $video, AnswerReports $answer): RedirectResponse
    {
        $answer->handle($request->actor(), $video, $request->reason(), $request->boolean('person_shown'), ETag::sent($request));

        return redirect()->to(PublicUrl::to('/admin/videos/reports'), 303);
    }
}
