<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions;

use App\Core\Areas\AreaTree;
use App\Core\RuleSets\NoActiveRuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Modules\Support\Models\Helpline;
use App\Modules\Support\Models\Hospital;

/**
 * Who to call and where to go, now (plan-WP-12 decision 9, FR-NTF-07, FR-NTF-08): 999, the helplines of the country and of this
 * place, and the hospitals of one upazila, those with an emergency room first. Covered or not makes no difference here.
 *
 * It never fails for want of data: 999 stands in the code, and a list that is not published is an empty list.
 */
final class EmergencyHelp
{
    public const string NUMBER = '999';

    public function __construct(private readonly RuleSetService $rules, private readonly AreaTree $areas) {}

    /**
     * @return array{
     *     number: string,
     *     helplines: list<array{id: string, nameBn: string, nameEn: string, number: string, available: string|null}>,
     *     hospitals: list<array{id: string, nameBn: string, nameEn: string, kind: string, phone: string|null, address: string|null, hasEmergency: bool, lat: string|null, lng: string|null}>
     * }
     */
    public function handle(?string $upazilaId = null): array
    {
        $place = $upazilaId === null ? null : $this->areas->findUpazila($upazilaId);

        return [
            'number' => self::NUMBER,
            'helplines' => $this->helplines($place === null ? [] : [$place->upazila->id, $place->district->id]),
            'hospitals' => $place === null ? [] : $this->hospitals($place->upazila->id),
        ];
    }

    /**
     * @param  list<string>  $areaIds
     * @return list<array{id: string, nameBn: string, nameEn: string, number: string, available: string|null}>
     */
    private function helplines(array $areaIds): array
    {
        $version = $this->version(RuleSetKind::Helplines);
        if ($version === null) {
            return [];
        }
        $rows = Helpline::query()->where('rule_set_id', $version)
            ->where(fn ($query) => $query->where('scope', 'national')->orWhereIn('area_id', $areaIds))->orderBy('sort')->orderBy('id')->get();

        return array_values($rows->map(fn (Helpline $row): array => [
            'id' => $row->id, 'nameBn' => $row->name_bn, 'nameEn' => $row->name_en, 'number' => $row->number, 'available' => $row->available,
        ])->all());
    }

    /** @return list<array{id: string, nameBn: string, nameEn: string, kind: string, phone: string|null, address: string|null, hasEmergency: bool, lat: string|null, lng: string|null}> */
    private function hospitals(string $upazilaId): array
    {
        $version = $this->version(RuleSetKind::Hospitals);
        if ($version === null) {
            return [];
        }
        $rows = Hospital::query()->where('rule_set_id', $version)->where('upazila_id', $upazilaId)
            ->orderByDesc('has_emergency')->orderBy('sort')->orderBy('id')->get();

        return array_values($rows->map(fn (Hospital $row): array => [
            'id' => $row->id, 'nameBn' => $row->name_bn, 'nameEn' => $row->name_en, 'kind' => $row->kind, 'phone' => $row->phone,
            'address' => $row->address, 'hasEmergency' => $row->has_emergency,
            'lat' => $row->lat === null ? null : (string) $row->lat, 'lng' => $row->lng === null ? null : (string) $row->lng,
        ])->all());
    }

    private function version(RuleSetKind $kind): ?string
    {
        try {
            return $this->rules->active($kind)->id;
        } catch (NoActiveRuleSet) {
            return null;
        }
    }
}
