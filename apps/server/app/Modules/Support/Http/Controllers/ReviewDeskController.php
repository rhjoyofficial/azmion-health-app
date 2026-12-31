<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Support\Actions\Reviews\ListDoctorNotes;
use App\Modules\Support\Actions\Reviews\ListReviews;
use App\Modules\Support\Actions\Reviews\PublishReview;
use App\Modules\Support\Actions\Reviews\RefuseReview;
use App\Modules\Support\Actions\Reviews\ReviewNumbers;
use App\Modules\Support\Http\Requests\DecideReviewRequest;
use App\Modules\Support\Support\ReviewReasons;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Reading reviews before anybody else does (AD-19, plan-WP-15 decision 36). Which of them somebody sees is asked by ReviewDesk. */
final class ReviewDeskController
{
    public function index(Request $request, #[CurrentUser] User $staff, ListReviews $reviews, ReviewNumbers $numbers, PermissionSet $roles): Response
    {
        return AuthPages::render('admin/reviews/list', [
            'list' => $reviews->handle($staff, $request)->toArray(),
            'reasons' => ['words' => ReviewReasons::WORDS_LEFT_OUT, 'whole' => ReviewReasons::REFUSED],
            // Who refuses what is the business of the admins: operations would read numbers about each other.
            'numbers' => in_array('ADM', $roles->rolesFor($staff), true) ? $numbers->handle() : null,
            'listUrl' => '/admin/reviews',
        ]);
    }

    public function notes(Request $request, #[CurrentUser] User $staff, ListDoctorNotes $notes): Response
    {
        return AuthPages::render('admin/reviews/notes', ['list' => $notes->handle($staff, $request)->toArray()]);
    }

    public function publish(string $review, #[CurrentUser] User $staff, PublishReview $publish): RedirectResponse
    {
        $publish->withWords($staff, strtolower($review));

        return self::back('published');
    }

    public function publishStars(DecideReviewRequest $request, string $review, #[CurrentUser] User $staff, PublishReview $publish): RedirectResponse
    {
        $publish->starsOnly($staff, strtolower($review), $request->reason());

        return self::back('stars_published');
    }

    public function refuse(DecideReviewRequest $request, string $review, #[CurrentUser] User $staff, RefuseReview $refuse): RedirectResponse
    {
        $refuse->refuse($staff, strtolower($review), $request->reason());

        return self::back('refused');
    }

    public function takeDown(DecideReviewRequest $request, string $review, #[CurrentUser] User $staff, RefuseReview $refuse): RedirectResponse
    {
        $refuse->takeDown($staff, strtolower($review), $request->reason());

        return self::back('taken_down');
    }

    /** The list as it was filtered: the next one stands on top. */
    private static function back(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("reviews.toast.{$toast}")]);

        return redirect()->back(303, fallback: '/admin/reviews');
    }
}
