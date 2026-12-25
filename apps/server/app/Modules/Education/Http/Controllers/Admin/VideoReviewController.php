<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Modules\Education\Actions\Review\AnswerReview;
use App\Modules\Education\Http\Requests\Admin\ReviewVideoRequest;
use App\Modules\Education\Http\Requests\VideoPress;
use App\Modules\Education\Support\ReviewPage;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The approval of the doctors' videos (plan-WP-23 decisions 14 and 15). */
final class VideoReviewController
{
    public function index(VideoPress $request, ReviewPage $page): Response
    {
        return Inertia::render('admin/videos/review', $page->props($request, $request->actor()));
    }

    public function store(ReviewVideoRequest $request, string $video, AnswerReview $answer): RedirectResponse
    {
        [$staff, $checks, $note, $version] = [$request->actor(), $request->checks(), $request->text('note'), ETag::sent($request)];
        $request->isApproved()
            ? $answer->approve($staff, $video, $checks, $note, $version)
            : $answer->sendBack($staff, $video, $checks, $note, $request->boolean('person_shown'), $version);

        return redirect()->to(PublicUrl::to('/admin/videos/review'), 303);
    }
}
