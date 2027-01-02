<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\DataRights\PersonDataRegistry;
use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\DataRights\CancelDataRequest;
use App\Modules\Accounts\Actions\DataRights\DownloadExport;
use App\Modules\Accounts\Actions\DataRights\KeepDependant;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Http\Middleware\BindDataSubject;
use App\Modules\Accounts\Http\Requests\DataRequestRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequestRows;
use App\Modules\Accounts\Support\DataRightsLists;
use App\Modules\Accounts\Support\Erasure\FamilySuccessor;
use App\Modules\Accounts\Support\LastKeepers;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as Answer;

/**
 * PA-97 "My data rights" of the patient website (plan-WP-08 decisions 29, 30 and 49). Thin: BindDataSubject and the Actions
 * decide who may ask for whom; the lists show the requests about the people the viewer may ask for. These routes carry
 * no `consent-current` (decision 24): the data rights stay reachable after the required consent was withdrawn.
 */
final class DataRightsController
{
    public function index(Request $request, DataRightsLists $lists, DataRequestRows $rows, SettingsService $settings, FamilySuccessor $successor, PersonDataRegistry $registry): Response
    {
        $viewer = AccountPages::user($request);
        $page = $lists->requests($viewer, ListQuery::from($request));

        $people = $lists->people($viewer);
        $own = BindDataSubject::person($request)->id;
        // Whom the accept of the own deletion would be refused for: these must be settled first (the "two waits").
        $sole = LastKeepers::leftBy($own);
        // And a holder whose family no other adult could take over is stopped there (FamilySuccessor): said before the asking.
        $handOver = $successor->isMissingFor($own);

        return AccountPages::render('data-rights', [
            'tabs' => AccountPages::tabs(BindDataSubject::person($request)),
            'people' => array_map(fn (array $person): array => [
                ...$person, ...($person['removed'] || ($warnings = $registry->warningsFor($person['personId'], $viewer->id)) === [] ? [] : ['deletionWarnings' => $warnings]),
                'requestUrl' => "/app/people/{$person['personId']}/data-requests", ...($person['personId'] === $own ? ['soleManagerOf' => $sole, 'handOverFirst' => $handOver] : []),
            ], $people),
            'deletionWaitDays' => $settings->int('data_rights.deletion_wait_days'),
            // What was deleted lives on in sealed copies for so long (plan-WP-25); whoever asks for a deletion is told.
            'copyDays' => $settings->int('retention.backups.days'),
            'selectedPersonId' => self::selected($request->query('person'), $people),
            'requests' => ['data' => $rows->forPage($page->data, $viewer), 'meta' => $page->meta, 'links' => $page->links],
            'exportLinkHours' => $settings->int('data_rights.export_link_hours'),
            'exportMaxDownloads' => $settings->int('data_rights.export_max_downloads'),
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
        ]);
    }

    /**
     * The person ?person= names, only when the page offers that person anyway. Any other id gives null: no error, and no
     * sign whether it exists.
     *
     * @param  list<array{personId: string, name: string, removed: bool}>  $people
     */
    private static function selected(mixed $asked, array $people): ?string
    {
        $asked = is_string($asked) ? strtolower($asked) : null;

        return in_array($asked, array_column($people, 'personId'), true) ? $asked : null;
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

    /** "Keep the record of {name}" (decision 51). */
    public function keep(Request $request, KeepDependant $keep): RedirectResponse
    {
        $keep->handle(AccountPages::user($request), (string) $request->route('req'));

        return back(303);
    }

    /**
     * The file itself. A refusal goes back to the page with its words (or the step-up dialog) instead of showing a problem
     * document; a JSON call gets the problem document. The page's button asks with an Inertia request, which cannot save
     * a file: that one is only checked, counts nothing, and sends the browser to this same address for the plain GET.
     */
    public function download(Request $request, DownloadExport $download): Answer
    {
        $viewer = AccountPages::user($request);
        $id = (string) $request->route('req');
        try {
            if ($request->headers->has('X-Inertia')) {
                $download->check($viewer, $id);

                // A path, not an address built from the request (OutboundLinksTest): the browser resolves it on its own host.
                return Inertia::location("/app/data-requests/{$id}/download");
            }

            return $request->isMethod('HEAD') ? $download->head($viewer, $id) : $download->handle($viewer, $id);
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
