<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Modules\Accounts\Actions\Consent\RenewConsent;
use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\AiListeningRequest;
use App\Modules\Accounts\Http\Requests\ConsentTicksRequest;
use App\Modules\Accounts\Http\Resources\ConsentResource;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\ConsentHistory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The consents of a person in the patient app (spec/05 M02, plan-WP-08 decisions 24, 28 and 50): `/me/...` is the own
 * person, `/profiles/{person}/...` a dependant the caller manages. A consent row is always loaded through its person.
 */
final class ConsentsController
{
    /**
     * `GET /me/consents` and `GET /profiles/{id}/consents` (decision 28): the person's rows, newest first, by cursor.
     *
     * @return Paginated<array<string, mixed>>
     */
    public function index(Request $request, ConsentHistory $history): Paginated
    {
        return $history->forApi(BindPerson::person($request), BindPerson::basis($request), ListQuery::from($request));
    }

    /**
     * `POST /me/consents` and `POST /profiles/{id}/consents` (IDEM, decision 50): the sign-up ticks given again, for the
     * own person or a dependant. The answer is the rows written.
     */
    public function store(ConsentTicksRequest $request, RenewConsent $renew, ConsentResource $resource): JsonResponse
    {
        $written = $renew->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->ticks(), $request->versions(), $request->shownLocale());

        return response()->json(['data' => $resource->rows(new Collection($written))], 201)->header('Cache-Control', 'no-store');
    }

    /** `PUT /profiles/{id}/ai-listening` (CR-07): the answer is what holds for the person now. */
    public function aiListening(AiListeningRequest $request, SetAiListening $set): JsonResponse
    {
        return response()->json(['enabled' => $set->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->enabled())])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Withdraws the sign-up tick this row is about (decision 24). A row of any other text answers 404, and so does a row
     * about one purpose alone (the AI listening switch): it never stands for the whole tick.
     */
    public function withdraw(Request $request, WithdrawConsent $withdraw, ConsentResource $resource): JsonResponse
    {
        $person = BindPerson::person($request);
        $row = ConsentRecord::query()->with('document')->where('person_id', $person->id)->whereNull('purpose')
            ->whereKey(strtolower((string) $request->route('consent')))->first() ?? throw new NotFoundHttpException;
        $key = (string) $row->document?->key;
        $written = $withdraw->handle(AccountPages::user($request), $person->id, $key);

        // Nothing was given any more: the answer is the row that says so.
        $written ??= ConsentRecord::query()->where('person_id', $person->id)->whereNull('purpose')
            ->whereHas('document', fn ($documents) => $documents->where('key', $key))
            ->orderByDesc('recorded_at')->orderByDesc('id')->first() ?? $row;

        return response()->json($resource->forApi($written))->header('Cache-Control', 'no-store');
    }
}
