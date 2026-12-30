<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\ListDutyAlerts;
use App\Modules\Vault\Actions\Alerts\ShowAlertPhone;
use App\Modules\Vault\Actions\Alerts\ShowDutyAlert;
use App\Modules\Vault\Actions\Alerts\TakeOverAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Http\Requests\AlertOutcomeRequest;
use App\Modules\Vault\Http\Requests\TakeOverRequest;
use App\Modules\Vault\Http\Resources\AlertResource;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The doctor app twin of CriticalAlertsController: the schemas DutyAlertRow, DutyAlert and DutyAlertPhone. */
final class DutyAlertsController
{
    public function __construct(private readonly AlertResource $resource, private readonly ShowDutyAlert $show) {}

    public function index(Request $request, ListDutyAlerts $list): JsonResponse
    {
        $page = $list->handle(VaultPages::user($request), ListQuery::from($request), $request->query('tab') === 'closed');

        return self::answer(['data' => $this->resource->rows(array_values($page->data))] + $page->toArray());
    }

    public function show(Request $request): JsonResponse
    {
        return $this->opened($request);
    }

    public function acknowledge(Request $request, AcknowledgeAlert $take): JsonResponse
    {
        $take->handle(VaultPages::user($request), self::id($request));

        return $this->opened($request);
    }

    public function takeOver(TakeOverRequest $request, TakeOverAlert $take): JsonResponse
    {
        $take->handle(VaultPages::user($request), self::id($request), $request->seen());

        return $this->opened($request);
    }

    /** The state alone: after the shift a finished alert can no longer be opened by the doctor who finished it. */
    public function outcome(AlertOutcomeRequest $request, WriteAlertOutcome $write): JsonResponse
    {
        $alert = $write->handle(VaultPages::user($request), self::id($request), $request->outcome(), $request->note());

        return self::answer(['data' => ['id' => $alert->id, 'state' => AlertResource::state($alert)]]);
    }

    public function phone(Request $request, ShowAlertPhone $show): JsonResponse
    {
        return self::answer(['data' => AlertResource::phone($show->handle(VaultPages::user($request), self::id($request)))]);
    }

    private function opened(Request $request): JsonResponse
    {
        return self::answer(['data' => $this->resource->detail($this->show->handle(VaultPages::user($request), self::id($request)))]);
    }

    /** @param  array<string, mixed>  $body */
    private static function answer(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'no-store');
    }

    private static function id(Request $request): string
    {
        return strtolower((string) $request->route('alert'));
    }
}
