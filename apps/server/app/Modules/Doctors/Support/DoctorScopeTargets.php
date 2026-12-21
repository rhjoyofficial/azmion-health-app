<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Settings\Contracts\ScopeTargets;
use App\Core\Settings\ScopeType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The specialities and doctors a setting override may name (plan-WP-09 decision 6). A search finds active
 * specialities by either name and approved doctors by name (doctors_full_name_trgm_index); a label is given for any
 * speciality or doctor an override already names, whatever its state now. One query per call.
 */
final class DoctorScopeTargets implements ScopeTargets
{
    public function scopeTypes(): array
    {
        return [ScopeType::Speciality, ScopeType::Doctor];
    }

    public function search(ScopeType $type, string $term, int $limit): array
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        if ($type === ScopeType::Doctor) {
            $query = DB::table('doctors')->where('status', 'approved')
                ->when($term !== '', fn (Builder $q) => $q->where('full_name', 'ilike', $like))
                ->orderBy('full_name');
            $label = 'full_name';
        } else {
            $label = $this->specialityName();
            $query = DB::table('specialities')->where('is_active', true)
                ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $name) => $name
                    ->where('name_en', 'ilike', $like)->orWhere('name_bn', 'ilike', $like)))
                ->orderBy($label);
        }
        $rows = $query->orderBy('id')->limit($limit)->get(['id', "{$label} as label"]);

        return array_values(array_map(fn (object $row): array => ['id' => (string) $row->id, 'label' => (string) $row->label], $rows->all()));
    }

    public function labels(ScopeType $type, array $ids): array
    {
        [$table, $column] = $type === ScopeType::Doctor ? ['doctors', 'full_name'] : ['specialities', $this->specialityName()];
        /** @var array<string, string> $labels */
        $labels = DB::table($table)->whereIn('id', $ids)->pluck($column, 'id')->map(fn (mixed $label): string => (string) $label)->all();

        return $labels;
    }

    private function specialityName(): string
    {
        return app()->getLocale() === 'bn' ? 'name_bn' : 'name_en';
    }
}
