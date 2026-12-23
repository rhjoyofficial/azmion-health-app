<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Actions\Moves\CancelOwnAccountMove;
use App\Modules\Accounts\Actions\Moves\StartOwnAccountMove;
use App\Modules\Accounts\Actions\Moves\StayInFamily;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\OwnAccountRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Http\Requests\StayInFamilyRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\Moves\PendingMove;
use App\Modules\Accounts\Support\Moves\StayOffer;
use App\Modules\Accounts\Support\PersonBasis;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PA-92, the move of a dependant to their own login (plan-WP-08 decision 38): a manager starts or cancels it here; the young
 * person accepts it on the invitations page, and is then asked on `/app/family/stay` whether to stay in the family.
 */
final class OwnAccountController
{
    private const string STAY = '/app/family/stay';

    public function show(Request $request, BirthDate $age, SettingsService $settings, PendingMove $pending): Response
    {
        $person = BindPerson::person($request);
        // The own person passes `person:manage` too; and before the age there is nothing to show.
        if (BindPerson::basis($request) !== PersonBasis::FamilyManager || $person->birth_date === null || ! $age->hasOwnAccountAge($person->birth_date)) {
            throw new NotFoundHttpException;
        }
        $url = self::url($person->id);
        $waiting = $pending->forPage($person->id, $url);

        return AccountPages::render('own-account', [
            'person' => ['personId' => $person->id, 'name' => $person->display_name],
            'ownAccountAge' => $settings->int('accounts.own_account_age'),
            'waitDays' => $pending->waitDays(AccountPages::user($request), $person->id),
            'pending' => $waiting,
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => ['start' => $waiting === null ? $url : null, 'back' => "/app/people/{$person->id}"],
        ]);
    }

    public function start(OwnAccountRequest $request, StartOwnAccountMove $start): RedirectResponse
    {
        $person = BindPerson::person($request);
        $start->handle(AccountPages::user($request), $person->id, $request->phone());

        return redirect()->to(self::url($person->id), 303);
    }

    public function cancel(Request $request, CancelOwnAccountMove $cancel): RedirectResponse
    {
        $cancel->handle(AccountPages::user($request), BindPerson::person($request)->id, strtolower((string) $request->route('invitation')));

        return back(303);
    }

    public function stay(Request $request, ConsentRows $consent): Response
    {
        $offer = StayOffer::of(AccountPages::user($request)) ?? throw new NotFoundHttpException;

        return AccountPages::render('own-account-stay', [
            'familyName' => $offer->group->name,
            'until' => $offer->forPage()['until'],
            'documents' => ConsentPages::documents($consent->current(AcceptInvitation::MEMBERSHIP)),
            'actions' => ['stay' => self::STAY, 'back' => '/app/family'],
        ]);
    }

    public function join(StayInFamilyRequest $request, StayInFamily $stay): RedirectResponse
    {
        $person = $stay->handle(AccountPages::user($request), $request->ticks(), $request->versions(), ShownLocale::of($request));

        // What to share back is the next question, on the page that exists (decision 17).
        return redirect()->to("/app/people/{$person->id}/sharing", 303);
    }

    private static function url(string $personId): string
    {
        return "/app/people/{$personId}/own-account";
    }
}
