<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Core\RuleSets\NoActiveRuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Vault\Actions\Alerts\ShowPatientAlert;
use App\Modules\Vault\Actions\Values\DeleteObservation;
use App\Modules\Vault\Actions\Values\ListValues;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Http\Requests\RecordValuesRequest;
use App\Modules\Vault\Http\Resources\AlertResource;
use App\Modules\Vault\Http\Resources\ObservationResource;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\SavedValue;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\ValueSource;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultAddress;
use App\Modules\Vault\Support\VaultListQuery;
use App\Modules\Vault\Support\VaultPages;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Response;

/** The measured values of a person (plan-WP-18 decisions 26, 29 and 36): the latest of each kind, one kind through time, save, delete. */
final class ValuesController
{
    /** What the last save came to, for the page of that person after it. Ids and the state alone, no word about health: it lies in the session. */
    private const string SAVED = 'vault_values_saved';

    public function __construct(
        private readonly VaultAccess $access,
        private readonly ListValues $values,
        private readonly ShowPatientAlert $alerts,
        private readonly AlertResource $resource,
    ) {}

    public function index(Request $request, SettingsService $settings, RuleSetService $rules, Clock $clock): Response
    {
        $person = BindPerson::person($request);
        $viewer = VaultPages::user($request);
        $rows = array_map(fn (ShownValue $value): array => ObservationResource::row($value, ['historyUrl' => VaultAddress::kind($person->id, $value->typeId)]), $this->values->latest($viewer, $person->id));
        $paper = $this->paper($request, $viewer, $person->id);
        VaultPages::logRead($request);
        $source = $paper === null ? ValueSource::Wellness : ValueSource::Report;

        return VaultPages::patient('values', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'values' => $rows,
            'form' => ! $source->right()->isFor(BindPerson::basis($request)) ? null : [
                // The page says so before anything is typed (decision 48).
                'isOpen' => $settings->bool('vault.values_open') && self::hasDangerList($rules),
                'source' => $source->value,
                'paper' => $paper === null ? null : ['id' => $paper->id, 'title' => $paper->title, 'occurredOn' => $paper->occurred_on->format('Y-m-d')],
                'kinds' => array_map(ObservationResource::kind(...), $this->values->kindsFor($source)),
                'maxValues' => RecordObservations::MAX,
                'now' => DhakaTime::toDhaka($clock->now())->format('Y-m-d\\TH:i'),
                'saveUrl' => VaultAddress::of($person->id, 'values'),
            ],
            'saved' => $this->saved($request, $viewer, $person->id),
            'alertUrl' => $this->alertUrl($viewer, $person->id),
            'backUrl' => VaultAddress::of($person->id),
        ]);
    }

    public function history(Request $request): Response
    {
        $person = BindPerson::person($request);
        $viewer = VaultPages::user($request);
        $kind = $this->values->kind((string) $request->route('type'));
        $page = $this->values->history($viewer, $person->id, VaultListQuery::from($request), $kind);
        $shown = ShownValue::of($page->data);
        VaultPages::logRead($request);
        $basis = BindPerson::basis($request);
        $papers = $this->papers($viewer, $person->id, $page->data);

        return VaultPages::patient('value-history', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'name' => $kind->label(app()->getLocale()),
            'values' => ['data' => array_map(fn (ShownValue $value): array => ObservationResource::row($value, [
                'paperUrl' => in_array($value->row->vault_item_id, $papers, true) ? VaultAddress::item($person->id, (string) $value->row->vault_item_id) : null,
                'deleteUrl' => self::mayDelete($viewer, $basis, $value->row) ? VaultAddress::of($person->id, "values/{$value->row->id}") : null,
            ]), $shown)] + $page->toArray(),
            'alertUrl' => $this->alertUrl($viewer, $person->id),
            'backUrl' => VaultAddress::of($person->id, 'values'),
        ]);
    }

    public function store(RecordValuesRequest $request, RecordObservations $record): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $saved = $record->handle(VaultPages::user($request), $personId, $request->source(), $request->values(), $request->vaultItemId(), $request->isPressureRight());
        $states = array_map(ObservationResource::alertState(...), $saved);
        $escalated = array_find($saved, fn (SavedValue $one): bool => ObservationResource::alertState($one) === 'escalated');
        $request->session()->flash(self::SAVED, [
            'personId' => $personId,
            'valueIds' => array_map(fn (SavedValue $one): string => $one->value->id, $saved),
            'alert' => match (true) {
                $escalated !== null => 'escalated',
                in_array('asked', $states, true) => 'asked',
                default => 'none',
            },
            'alertId' => $escalated?->alert?->id,
        ]);

        return redirect(VaultAddress::of($personId, 'values'), 303);
    }

    public function destroy(Request $request, DeleteObservation $delete): RedirectResponse
    {
        $delete->handle(VaultPages::user($request), BindPerson::person($request)->id, strtolower((string) $request->route('value')));

        return redirect()->back(303);
    }

    /** @return array<string, mixed>|null the state itself, decision 36 (a): asked, or the whole emergency block at once */
    private function saved(Request $request, User $viewer, string $personId): ?array
    {
        $saved = $request->session()->get(self::SAVED);
        if (! is_array($saved) || $saved['personId'] !== $personId) {
            return null;
        }
        $alertId = $saved['alertId'];
        $values = ShownValue::of($this->access->values($viewer, $personId)->whereIn('observations.id', $saved['valueIds'])->orderBy('observations.id')->get());

        return [
            'count' => count($saved['valueIds']), 'alert' => $saved['alert'],
            'warnings' => array_values(array_unique(array_filter(array_column(array_map(ObservationResource::row(...), $values), 'warning')))),
            'emergency' => is_string($alertId) ? $this->resource->patient($this->alerts->handle($viewer, $personId, $alertId)) : null,
        ];
    }

    private function alertUrl(User $viewer, string $personId): ?string
    {
        $alertId = $this->alerts->waiting($viewer, $personId);

        return $alertId === null ? null : VaultAddress::of($personId, "alerts/{$alertId}");
    }

    /** The report whose numbers are typed, `?item=`: another one's, a deleted or a hidden one is no report here. */
    private function paper(Request $request, User $viewer, string $personId): ?VaultItem
    {
        $wanted = $request->query('item');

        return is_string($wanted) && Str::isUuid($wanted) && VaultRight::ConfirmValue->isFor(BindPerson::basis($request))
            ? $this->access->items($viewer, $personId)->find(strtolower($wanted)) : null;
    }

    /**
     * @param  array<array-key, Observation>  $values
     * @return list<string> the papers of these values that this reader can open now
     */
    private function papers(User $viewer, string $personId, array $values): array
    {
        $ids = array_values(array_unique(array_filter(array_column($values, 'vault_item_id'))));

        return $ids === [] ? [] : array_values($this->access->items($viewer, $personId)->whereIn('vault_items.id', $ids)->pluck('vault_items.id')->all());
    }

    /** The button only; DeleteObservation asks again, and whether a doctor was shown the value. */
    private static function mayDelete(User $viewer, PersonBasis $basis, Observation $value): bool
    {
        return $value->folded_into_alert_id === null && ! $value->is_critical && in_array($value->source, ['report', 'wellness'], true)
            && (VaultRight::isOwnSide($basis) || ($basis === PersonBasis::Caregiver && $value->entered_by === $viewer->id));
    }

    private static function hasDangerList(RuleSetService $rules): bool
    {
        try {
            $rules->active(RuleSetKind::CriticalValues);

            return true;
        } catch (NoActiveRuleSet) {
            return false;
        }
    }
}
