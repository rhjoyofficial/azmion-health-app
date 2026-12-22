<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\DataRights\CancelDataRequest;
use App\Modules\Accounts\Actions\DataRights\DownloadExport;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Http\Middleware\BindDataSubject;
use App\Modules\Accounts\Http\Requests\DataRequestRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequestRows;
use App\Modules\Accounts\Support\DataRightsLists;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as Answer;

/**
 * PA-97 "My data rights" of the patient website (plan-WP-08 decisions 29, 30 and 49). Thin: BindDataSubject and the Actions
 * decide who may ask for whom; the lists show the requests about the people the viewer may ask for. These routes carry
 * no `consent-current` (decision 24): the data rights stay reachable after the required consent was withdrawn.
 */
final class DataRightsController
{
    public function index(Request $request, DataRightsLists $lists, DataRequestRows $rows, SettingsService $settings): Response
    {
        $viewer = AccountPages::user($request);
        $page = $lists->requests($viewer, ListQuery::from($request));

        return AccountPages::render('data-rights', [
            'tabs' => AccountPages::tabs(BindDataSubject::person($request)),
            'people' => array_map(fn (array $person): array => [...$person, 'requestUrl' => "/app/people/{$person['personId']}/data-requests"], $lists->people($viewer)),
            'requests' => ['data' => $rows->forPage($page->data, $viewer), 'meta' => $page->meta, 'links' => $page->links],
            'exportLinkHours' => $settings->int('data_rights.export_link_hours'),
            'exportMaxDownloads' => $settings->int('data_rights.export_max_downloads'),
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
        ]);
    }

    public function store(DataRequestRequest $request, MakeDataRequest $make): RedirectResponse
    {
        $make->handle(AccountPages::user($request), BindDataSubject::person($request)->id, $request->type(), $request->details());

        return back(303);
    }

    public function cancel(Request $request, CancelDataRequest $cancel): RedirectResponse
    {
        $cancel->handle(AccountPages::user($request), (string) $request->route('req'));

        return back(303);
    }

    /**
     * The file itself. The browser asks for it with a plain link, so a refusal goes back to the page with its words (or
     * the step-up dialog) instead of showing a problem document; a JSON call gets the problem document.
     */
    public function download(Request $request, DownloadExport $download): Answer
    {
        try {
            return $download->handle(AccountPages::user($request), (string) $request->route('req'));
        } catch (AuthProblem|AccountsProblem $problem) {
            if ($request->expectsJson()) {
                throw $problem;
            }
            $back = redirect('/app/account/data-rights', 303);

            return $problem instanceof AuthProblem
                ? $back->with(AuthProblem::FLASH, ['code' => $problem->problem, 'minutes' => $problem->minutes])
                : $back->withErrors([$problem->field => $problem->words()]);
        }
    }
}
