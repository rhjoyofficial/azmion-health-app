<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Ui\Words;
use App\Modules\Accounts\Actions\Caregivers\ChangeCaregiverScopes;
use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Accounts\Actions\Caregivers\InviteCaregiver;
use App\Modules\Accounts\Actions\Invitations\CancelInvitation;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\CaregiverRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\CaregiverAgreement;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\CaregiverLists;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\IssuedCode;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Caregivers (plan-WP-08 decisions 21 and 22, PA-90): the lists, linking one by phone, changing and ending a link. */
final class CaregiverController
{
    private const string LIST = '/app/caregivers';

    public function index(Request $request, CaregiverLists $lists, Families $families): Response
    {
        $user = AccountPages::user($request);

        return AccountPages::render('caregivers', ['tabs' => AccountPages::tabs($families->ownPerson($user))] + $lists->forPage($user));
    }

    public function create(Request $request, CaregiverLinks $links, ConsentRows $consent): Response
    {
        $person = BindPerson::person($request);

        return $this->form($request, $links, $person, [
            'link' => null,
            'document' => ConsentPages::documents($consent->current(InviteCaregiver::CONSENT))[0],
            'issuedCode' => IssuedCode::take($request, IssuedCode::CAREGIVER, $person->id),
            'actions' => ['submit' => "/app/people/{$person->id}/caregivers", 'remove' => null, 'back' => self::LIST],
        ]);
    }

    public function store(CaregiverRequest $request, InviteCaregiver $invite): RedirectResponse
    {
        $person = BindPerson::person($request);
        $issued = $invite->handle(AccountPages::user($request), $person->id, $request->phone(), $request->scopes(), $request->endPresetDays(), $request->versions(), ShownLocale::of($request));
        IssuedCode::put($request, IssuedCode::CAREGIVER, $issued);

        return redirect()->to("/app/people/{$person->id}/caregivers/new", 303);
    }

    public function cancel(Request $request, CancelInvitation $cancel): RedirectResponse
    {
        $cancel->caregiver(AccountPages::user($request), BindPerson::person($request)->id, strtolower((string) $request->route('invitation')));

        return back(303);
    }

    public function show(Request $request, CaregiverLinks $links, PersonGuard $guard, CaregiverAgreement $agreement): Response
    {
        $link = $links->find(self::linkId($request));
        $guard->authorize(AccountPages::user($request), (string) $link->person_id, Scope::Manage);
        $url = "/app/caregiver-links/{$link->id}";

        return $this->form($request, $links, Person::query()->findOrFail($link->person_id), [
            'link' => [
                'linkId' => $link->id,
                'caregiverName' => (string) Person::query()->where('user_id', $link->caregiver_user_id)->value('display_name'),
                'scopes' => $links->scopesOf($link),
                'formClosed' => $agreement->among([$link->id], CaregiverAgreement::CONSULT_FORM) === [],
                'validUntil' => CaregiverLists::until($link),
                'acceptedAt' => PeopleLists::iso($link->accepted_at),
            ],
            'document' => null,
            'issuedCode' => null,
            'actions' => ['submit' => $url, 'remove' => $url, 'back' => self::LIST],
        ]);
    }

    public function update(CaregiverRequest $request, ChangeCaregiverScopes $change): RedirectResponse
    {
        $change->handle(AccountPages::user($request), self::linkId($request), $request->scopes(), $request->keepsEnd(), $request->endPresetDays());

        return self::toList('changed');
    }

    public function destroy(Request $request, EndCaregiverLink $end): RedirectResponse
    {
        $end->handle(AccountPages::user($request), self::linkId($request));

        return self::toList('removed');
    }

    /** To the list, away from the button that was pressed, so a toast says what happened (it names nobody). */
    private static function toList(string $done): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("accounts.caregivers.toast.{$done}")]);

        return redirect()->to(self::LIST, 303);
    }

    /** @param  array<string, mixed>  $props */
    private function form(Request $request, CaregiverLinks $links, Person $person, array $props): Response
    {
        return AccountPages::render('caregiver-link', $props + [
            'person' => ['personId' => $person->id, 'name' => $person->display_name],
            'scopesOffered' => $links->offered(),
            'endPresetsDays' => $links->endPresets(),
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
        ]);
    }

    private static function linkId(Request $request): string
    {
        return strtolower((string) $request->route('link'));
    }
}
