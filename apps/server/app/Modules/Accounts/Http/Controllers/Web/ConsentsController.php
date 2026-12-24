<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\Consent\GiveOptionalConsent;
use App\Modules\Accounts\Actions\Consent\RenewConsent;
use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\AiListeningRequest;
use App\Modules\Accounts\Http\Requests\ConsentTicksRequest;
use App\Modules\Accounts\Http\Requests\WithdrawConsentRequest;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\ConsentAnswers;
use App\Modules\Accounts\Support\ConsentHistory;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\DueDependants;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\PersonBasis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The consents of a person on the patient website (plan-WP-08 decisions 24, 28 and 50). Thin: each route is one Action. */
final class ConsentsController
{
    /** How many people the person picker of the page lists (the own person and the dependants managed). */
    private const int PEOPLE = 50;

    /** PA-96 Consent history (decision 28): the rows of one person, with what can be switched or withdrawn from here. */
    public function index(Request $request, ConsentHistory $history, PeopleLists $lists, ConsentStatus $status, AiListeningStatus $listening, ConsentAnswers $answers): Response
    {
        $viewer = AccountPages::user($request);
        $person = BindPerson::person($request);
        $own = $person->user_id === $viewer->id ? $person : Person::query()->where('user_id', $viewer->id)->firstOrFail();
        $base = "/app/people/{$person->id}";
        $required = $status->stateOf($person->id, 'signup_required') === 'given';
        $optional = $status->stateOf($person->id, 'signup_optional') === 'given';

        return AccountPages::render('consents', [
            'tabs' => AccountPages::tabs($own),
            'person' => ['personId' => $person->id, 'name' => $person->display_name],
            'people' => array_map(fn (array $ref): array => [...$ref, 'url' => "/app/people/{$ref['personId']}/consents"], $lists->managed($viewer, self::PEOPLE)),
            'records' => $history->forPage($person, BindPerson::basis($request), ListQuery::from($request))->toArray(),
            'aiListening' => $listening->allowed($person->id),
            'requiredGiven' => $required,
            'optionalGiven' => $optional,
            'neverGiven' => $answers->neverGiven($person->id),
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => [
                'aiListening' => "{$base}/ai-listening",
                'withdrawOptional' => $optional ? "{$base}/consents/signup_optional/withdraw" : null,
                'withdrawRequired' => $required ? "{$base}/consents/signup_required/withdraw" : null,
                // The way back after the required tick was withdrawn, or never given (review W8E1, M10).
                'agree' => match (true) {
                    $required => null,
                    BindPerson::basis($request) === PersonBasis::Own => '/app/consent/renew',
                    default => "{$base}/consents/renew",
                },
                // The way back of the optional tick; the required one is asked first.
                'agreeOptional' => ! $optional && $status->isCurrentFor($person->id) ? "{$base}/consents/optional" : null,
                'dataRights' => '/app/account/data-rights',
            ],
        ]);
    }

    /**
     * "Read the text" of a consent row: the frozen words of a patient text that is or was published (decision 28). A
     * draft, and a text written for doctors or partners, answers 404 (decision 25).
     */
    public function text(Request $request): JsonResponse
    {
        $document = ConsentDocument::query()->whereKey(strtolower((string) $request->route('doc')))
            ->where('audience', 'patient')->whereIn('status', ['published', 'retired'])->first() ?? throw new NotFoundHttpException;

        return response()->json(['title' => (string) $document->title, 'body' => ConsentPages::paragraphs((string) $document->body)]);
    }

    /**
     * Consent for a dependant again (decision 50): the sign-up texts that are due for this one person. The own person
     * uses WP-07's page; a person with nothing due has nothing to ask.
     */
    public function showRenew(Request $request, ConsentStatus $status, AiListeningStatus $listening): Response|RedirectResponse
    {
        $person = BindPerson::person($request);
        if (BindPerson::basis($request) === PersonBasis::Own) {
            return redirect('/app/consent/renew', 303);
        }
        $due = $status->dueFor($person->id, app()->getLocale());
        if ($due->isEmpty()) {
            return redirect("/app/people/{$person->id}/consents", 303);
        }

        return AccountPages::render('consent-renew-person', [
            'person' => ['personId' => $person->id, 'name' => $person->display_name],
            'own' => false,
            'documents' => ConsentPages::documents($due, true),
            'aiListeningOff' => $listening->withdrawnAlone($person->id),
            'problem' => AccountPages::problem($request),
            'actions' => ['submit' => "/app/people/{$person->id}/consents/renew", 'back' => '/app/family'],
        ]);
    }

    public function submitRenew(ConsentTicksRequest $request, RenewConsent $renew, DueDependants $dependants): RedirectResponse
    {
        $viewer = AccountPages::user($request);
        if (BindPerson::basis($request) === PersonBasis::Own) {
            return redirect('/app/consent/renew', 303);
        }
        $renew->handle($viewer, BindPerson::person($request)->id, $request->ticks(), $request->versions(), $request->shownLocale());

        return redirect($dependants->nextUrl($viewer) ?? '/app/family', 303);
    }

    /** The optional sign-up text of one person, to give it back after it was withdrawn (review of group C, L2): the own person or a dependant. */
    public function showOptional(Request $request, ConsentStatus $status): Response|RedirectResponse
    {
        $person = BindPerson::person($request);
        $optional = $status->current(app()->getLocale())->where('key', GiveOptionalConsent::KEY);
        if ($optional->isEmpty() || $status->stateOf($person->id, GiveOptionalConsent::KEY) === 'given' || ! $status->isCurrentFor($person->id)) {
            return redirect("/app/people/{$person->id}/consents", 303);
        }

        return AccountPages::render('consent-renew-person', [
            'person' => ['personId' => $person->id, 'name' => $person->display_name],
            'own' => BindPerson::basis($request) === PersonBasis::Own,
            'documents' => ConsentPages::documents($optional, true),
            // This text says nothing about AI listening.
            'aiListeningOff' => false,
            'problem' => AccountPages::problem($request),
            'actions' => ['submit' => "/app/people/{$person->id}/consents/optional", 'back' => "/app/people/{$person->id}/consents"],
        ]);
    }

    public function submitOptional(ConsentTicksRequest $request, GiveOptionalConsent $give): RedirectResponse
    {
        $person = BindPerson::person($request);
        $give->handle(AccountPages::user($request), $person->id, $request->ticks(), $request->versions(), $request->shownLocale());

        return redirect("/app/people/{$person->id}/consents", 303);
    }

    /** The AI listening switch (decision 24, CR-07): no step-up either way. */
    public function aiListening(AiListeningRequest $request, SetAiListening $set): RedirectResponse
    {
        $set->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->enabled());

        return back(303);
    }

    public function withdraw(WithdrawConsentRequest $request, WithdrawConsent $withdraw): RedirectResponse
    {
        $user = AccountPages::user($request);
        $person = BindPerson::person($request);
        $withdraw->handle($user, $person->id, $request->key());

        // The own required tick is withdrawn: the re-consent page is the one page left (decision 24).
        return $request->key() === 'signup_required' && $person->user_id === $user->id ? redirect('/app/consent/renew', 303) : back(303);
    }
}
