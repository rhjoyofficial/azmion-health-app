<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Resources;

use App\Core\Time\DhakaTime;
use App\Modules\Vault\Models\ObservationType;
use App\Modules\Vault\Support\OtherUnits;
use App\Modules\Vault\Support\SavedValue;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\ValueSource;

/** A measured value: the row of the pages (types/vault-pages.d.ts, ValueRow) and `Observation` of the API (FHIR Observation). */
final class ObservationResource
{
    /**
     * @param  array{historyUrl?: string|null, paperUrl?: string|null, deleteUrl?: string|null}  $links
     * @return array<string, mixed>
     */
    public static function row(ShownValue $value, array $links = []): array
    {
        return [
            'name' => $value->nameIn(app()->getLocale()),
            'number' => $value->number,
            'unit' => $value->row->unit,
            'range' => $value->low === null && $value->high === null ? null : ['low' => $value->low, 'high' => $value->high],
            'isOutsideRange' => $value->isOutsideRange,
            'isDangerous' => $value->row->is_critical,
            'warning' => self::warning($value),
            'observedAt' => $value->row->observed_at->toIso8601String(),
            'source' => $value->row->source,
            'isReportWithdrawn' => $value->isReportWithdrawn,
            'historyUrl' => $links['historyUrl'] ?? null,
            'paperUrl' => $links['paperUrl'] ?? null,
            'deleteUrl' => $links['deleteUrl'] ?? null,
        ];
    }

    /**
     * On the page of a shared paper, for the doctor: what the row says of the value itself, and nothing of who typed it or how to change it.
     *
     * @return array<string, mixed>
     */
    public static function shared(ShownValue $value): array
    {
        return array_diff_key(self::row($value), array_flip(['source', 'isReportWithdrawn', 'historyUrl', 'paperUrl', 'deleteUrl']));
    }

    /** @return array<string, mixed> */
    public static function api(ShownValue $value): array
    {
        return [
            'id' => $value->row->id,
            'type_id' => $value->typeId,
            'code' => $value->row->code,
            'name_bn' => $value->name['bn'],
            'name_en' => $value->name['en'],
            'number' => $value->number,
            'unit' => $value->row->unit,
            'ref_low' => $value->low,
            'ref_high' => $value->high,
            'is_outside_range' => $value->isOutsideRange,
            'is_dangerous' => $value->row->is_critical,
            'warning' => self::warning($value),
            'observed_at' => $value->row->observed_at->toIso8601String(),
            'source' => $value->row->source,
            'vault_item_id' => $value->row->vault_item_id,
            'is_report_withdrawn' => $value->isReportWithdrawn,
        ];
    }

    /**
     * `DutyAlertValue` of the API, for the doctor on duty: without the ids of the value and of the report (plan-WP-18 decision 32).
     *
     * @return array{name_bn: string, name_en: string, number: string, unit: string|null, ref_low: string|null, ref_high: string|null, observed_at: string, source: string, is_report_withdrawn: bool}
     */
    public static function duty(ShownValue $value): array
    {
        return [
            'name_bn' => $value->name['bn'],
            'name_en' => $value->name['en'],
            'number' => $value->number,
            'unit' => $value->row->unit,
            'ref_low' => $value->low,
            'ref_high' => $value->high,
            'observed_at' => $value->row->observed_at->toIso8601String(),
            'source' => $value->row->source,
            'is_report_withdrawn' => $value->isReportWithdrawn,
        ];
    }

    /** The words beside it: not checked, too old for an alert, or nobody was told. In the language of the reader. */
    private static function warning(ShownValue $value): ?string
    {
        return $value->answer?->words(DhakaTime::toDhaka($value->row->observed_at)->format('d/m/Y'));
    }

    /** @return array{id: string, name: string, unit: string, otherUnit: string|null} a box of the form */
    public static function kind(ObservationType $type): array
    {
        return ['id' => $type->id, 'name' => $type->label(app()->getLocale()), 'unit' => $type->unit, 'otherUnit' => OtherUnits::of($type->code)];
    }

    /** @return array<string, mixed> `ObservationType` of the API */
    public static function apiKind(ObservationType $type): array
    {
        return ['id' => $type->id, 'sources' => array_column(array_filter(ValueSource::cases(), fn (ValueSource $source): bool => $source->takes($type->value_group)), 'value'), 'code' => $type->code, 'name_bn' => $type->label('bn'), 'name_en' => $type->label('en'), 'unit' => $type->unit, 'other_unit' => OtherUnits::of($type->code)];
    }

    /** What became of the danger check of one saved value: nobody had to be asked, a doctor was asked, or no doctor is there. */
    public static function alertState(SavedValue $saved): string
    {
        return $saved->alert === null ? 'none' : ($saved->alert->escalated_at === null ? 'asked' : 'escalated');
    }
}
