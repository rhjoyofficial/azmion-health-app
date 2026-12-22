<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\AiListeningRequest;
use App\Modules\Accounts\Http\Requests\WithdrawConsentRequest;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\ConsentHistory;
use App\Modules\Accounts\Support\PeopleLists;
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
    public function index(Request $request, ConsentHistory $history, PeopleLists $lists, ConsentStatus $status, AiListeningStatus $listening): Response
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
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => [
                'aiListening' => "{$base}/ai-listening",
                'withdrawOptional' => $optional ? "{$base}/consents/signup_optional/withdraw" : null,
                'withdrawRequired' => $required ? "{$base}/consents/signup_required/withdraw" : null,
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

        return response()->json(['title' => (string) $document->title, 'body' => (string) $document->body]);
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
