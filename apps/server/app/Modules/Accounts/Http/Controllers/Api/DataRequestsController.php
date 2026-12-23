<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Actions\DataRights\CancelDataRequest;
use App\Modules\Accounts\Actions\DataRights\DownloadExport;
use App\Modules\Accounts\Actions\DataRights\KeepDependant;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Http\Middleware\BindDataSubject;
use App\Modules\Accounts\Http\Requests\DataRequestRequest;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\DataRequestRows;
use App\Modules\Accounts\Support\DataRightsLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The data rights of the patient app (spec/05 M02; plan-WP-08 decisions 29 and 30): `/me/data-requests` is the caller's
 * own person, `/profiles/{person}/data-requests` a dependant they manage (or one removed inside the restore window, an
 * export only). A request is found only through its person, so a stranger's id answers 404.
 */
final class DataRequestsController
{
    public function __construct(private readonly DataRequestRows $rows) {}

    public function index(Request $request, DataRightsLists $lists): JsonResponse
    {
        $page = $lists->requestsOf(BindDataSubject::person($request), ListQuery::from($request));

        return response()->json(['data' => $this->rows->forApiList($page->data, AccountPages::user($request)), 'meta' => $page->meta, 'links' => $page->links])
            ->header('Cache-Control', 'no-store');
    }

    /** 201 with the new request; 200 with the open one when an export or a deletion is already open (decision 29). */
    public function store(DataRequestRequest $request, MakeDataRequest $make): JsonResponse
    {
        [$made, $new] = $make->handle(AccountPages::user($request), BindDataSubject::person($request)->id, $request->type(), $request->details());

        return $this->answer($made, $request)->setStatusCode($new ? 201 : 200);
    }

    public function cancel(Request $request, CancelDataRequest $cancel): JsonResponse
    {
        return $this->answer($cancel->handle(AccountPages::user($request), (string) $request->route('req')), $request);
    }

    /** Keep the record of a dependant (decision 51). */
    public function keep(Request $request, KeepDependant $keep): JsonResponse
    {
        return $this->answer($keep->handle(AccountPages::user($request), (string) $request->route('req')), $request);
    }

    /** The zip itself, in this answer: there is no link to it. */
    public function download(Request $request, DownloadExport $download): Response
    {
        $viewer = AccountPages::user($request);
        $id = (string) $request->route('req');

        return $request->isMethod('HEAD') ? $download->head($viewer, $id) : $download->handle($viewer, $id);
    }

    private function answer(DataRightsRequest $made, Request $request): JsonResponse
    {
        return response()->json($this->rows->forApi($made, AccountPages::user($request)))->header('Cache-Control', 'no-store');
    }
}
