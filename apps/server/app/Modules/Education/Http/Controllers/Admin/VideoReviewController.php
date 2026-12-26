<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Modules\Education\Actions\Review\AnswerReview;
use App\Modules\Education\Http\Requests\Admin\ReviewVideoRequest;
use App\Modules\Education\Http\Requests\VideoPress;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\KnownFilm;
use App\Modules\Education\Support\ReviewPage;
use App\Modules\Education\Support\VideoSide;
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

    /**
     * Then the next one that waits. But a film that was marked and can still be watched in another video asks for one more decision,
     * and the page of this video lists where (decision 18).
     */
    public function store(ReviewVideoRequest $request, string $video, AnswerReview $answer): RedirectResponse
    {
        [$staff, $checks, $note, $version] = [$request->actor(), $request->checks(), $request->text('note'), ETag::sent($request)];
        $request->isApproved()
            ? $answer->approve($staff, $video, $checks, $note, $version)
            : $answer->sendBack($staff, $video, $checks, $note, $request->boolean('person_shown'), $version);
        $isLiveElsewhere = $request->boolean('person_shown') && KnownFilm::stillLive(HealthVideo::query()->findOrFail($video)) !== [];

        return redirect()->to($isLiveElsewhere ? VideoSide::Company->to($video) : PublicUrl::to('/admin/videos/review'), 303);
    }
}
