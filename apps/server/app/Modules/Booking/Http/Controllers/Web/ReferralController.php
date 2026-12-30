<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Referrals\AnswerReferral;
use App\Modules\Booking\Actions\Referrals\BookReferral;
use App\Modules\Booking\Actions\Referrals\ListReferrals;
use App\Modules\Booking\Http\Requests\BookRequest;
use App\Modules\Booking\Http\Requests\ConsultConsentRequest;
use App\Modules\Booking\Http\Support\ReferralPages;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** The referrals of a person: read, say yes or no, book (plan-WP-12 decision 43, PA-38). */
final class ReferralController
{
    public function index(Request $request, ListReferrals $list, ReferralPages $pages): Response
    {
        $personId = BindPerson::person($request)->id;

        return AuthPages::render('patient/referrals/index', $pages->list(BindPerson::basis($request), $personId,
            $list->handle(AccountPages::user($request), $personId, ListQuery::from($request))));
    }

    public function show(Request $request, string $person, string $referral, ListReferrals $list, ReferralPages $pages): Response
    {
        $personId = BindPerson::person($request)->id;

        return AuthPages::render('patient/referrals/show', $pages->show(BindPerson::basis($request), $personId,
            $list->one(AccountPages::user($request), $personId, strtolower($referral))));
    }

    public function accept(ConsultConsentRequest $request, string $person, string $referral, AnswerReferral $answer): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $answer->yes(AccountPages::user($request), $personId, strtolower($referral), $request->integer('version'), $request->string('shown_locale')->toString());

        return redirect(ReferralPages::url($personId, strtolower($referral)), 303);
    }

    public function decline(Request $request, string $person, string $referral, AnswerReferral $answer): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $answer->no(AccountPages::user($request), $personId, strtolower($referral));

        return redirect(ReferralPages::url($personId, strtolower($referral)), 303);
    }

    public function book(BookRequest $request, string $person, string $referral, BookReferral $book): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $booking = $book->handle(AccountPages::user($request), $personId, strtolower($referral), $request->order());

        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $booking->id], 303);
    }
}
