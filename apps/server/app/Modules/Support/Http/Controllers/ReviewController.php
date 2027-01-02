<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Reviews\GiveReview;
use App\Modules\Support\Actions\Reviews\OwnReview;
use App\Modules\Support\Actions\Reviews\TakeBackReview;
use App\Modules\Support\Http\Requests\GiveReviewRequest;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The review of one consult, for the patient's side (plan-WP-15 decisions 35 and 39; types/review-pages.d.ts). */
final class ReviewController
{
    public function show(string $consult, #[CurrentUser] User $reader, OwnReview $own): Response
    {
        return AuthPages::render('patient/reviews/one', [
            'consult' => $own->show($reader, strtolower($consult)),
            'mostLetters' => GiveReviewRequest::MOST_LETTERS,
            'reviewUrl' => self::url($consult),
            'complaintUrl' => '/app/complaints',
        ]);
    }

    public function give(GiveReviewRequest $request, string $consult, #[CurrentUser] User $author, GiveReview $give): RedirectResponse
    {
        $give->handle($author, strtolower($consult), $request->stars(), $request->words());

        return self::back($consult, 'given');
    }

    public function takeBack(string $consult, #[CurrentUser] User $author, TakeBackReview $take): RedirectResponse
    {
        $take->handle($author, strtolower($consult));

        return self::back($consult, 'taken_back');
    }

    private static function back(string $consult, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("reviews.toast.{$toast}")]);

        return redirect()->to(PublicUrl::to(self::url($consult)), 303);
    }

    private static function url(string $consult): string
    {
        return '/app/consults/'.strtolower($consult).'/review';
    }
}
