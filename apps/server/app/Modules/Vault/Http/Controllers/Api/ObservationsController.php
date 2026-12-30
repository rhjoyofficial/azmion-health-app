<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Api;

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Values\DeleteObservation;
use App\Modules\Vault\Actions\Values\ListValues;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Http\Requests\RecordValuesRequest;
use App\Modules\Vault\Http\Resources\ObservationResource;
use App\Modules\Vault\Support\SavedValue;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\VaultListQuery;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The patient app twin of ValuesController: the schema Observation. */
final class ObservationsController
{
    public function index(Request $request, ListValues $values): JsonResponse
    {
        $filter = $request->query('filter');
        $code = is_array($filter) && is_string($filter['code'] ?? null) ? $filter['code'] : null;
        $list = VaultListQuery::from($request)->filters(['code' => fn ($query) => $query]);
        $page = $values->history(VaultPages::user($request), BindPerson::person($request)->id, $list, $code);
        VaultPages::logRead($request);

        return response()->json(['data' => array_map(ObservationResource::api(...), ShownValue::of($page->data))] + $page->toArray())->header('Cache-Control', 'no-store');
    }

    public function store(RecordValuesRequest $request, RecordObservations $record): JsonResponse
    {
        $saved = $record->handle(VaultPages::user($request), BindPerson::person($request)->id, $request->source(), $request->values(), $request->vaultItemId());
        $shown = ShownValue::of(array_map(fn (SavedValue $one) => $one->value, $saved));

        return response()->json(['data' => array_map(fn (ShownValue $value, SavedValue $one): array => [
            ...ObservationResource::api($value), 'alert' => ObservationResource::alertState($one), 'alert_id' => $one->alert?->escalated_at === null ? null : $one->alert->id,
        ], $shown, $saved)], 201)->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, DeleteObservation $delete): Response
    {
        $delete->handle(VaultPages::user($request), BindPerson::person($request)->id, strtolower((string) $request->route('value')));

        return response()->noContent();
    }

    /** What may be typed now, in the order of the form; nothing while the form is shut. */
    public function kinds(ListValues $values, SettingsService $settings): JsonResponse
    {
        $kinds = $settings->bool('vault.values_open') ? $values->kinds() : [];

        return response()->json(['data' => array_map(ObservationResource::apiKind(...), $kinds)])->header('Cache-Control', 'no-store');
    }
}
