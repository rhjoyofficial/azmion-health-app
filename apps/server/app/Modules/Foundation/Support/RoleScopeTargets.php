<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Settings\Contracts\ScopeTargets;
use App\Core\Settings\ScopeType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The roles a setting override may name (plan-WP-09 decision 6): every role, system and custom, found by its name in
 * either language or its code, labelled in the request's language. One query per call.
 */
final class RoleScopeTargets implements ScopeTargets
{
    public function scopeTypes(): array
    {
        return [ScopeType::Role];
    }

    public function search(ScopeType $type, string $term, int $limit): array
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $name = $this->nameColumn();
        $rows = DB::table('roles')
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->where('name_en', 'ilike', $like)->orWhere('name_bn', 'ilike', $like)->orWhere('code', 'ilike', $like)))
            ->orderBy($name)
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', "{$name} as label"]);

        return array_values(array_map(fn (object $row): array => ['id' => (string) $row->id, 'label' => (string) $row->label], $rows->all()));
    }

    public function labels(ScopeType $type, array $ids): array
    {
        /** @var array<string, string> $labels */
        $labels = DB::table('roles')->whereIn('id', $ids)->pluck($this->nameColumn(), 'id')->map(fn (mixed $label): string => (string) $label)->all();

        return $labels;
    }

    private function nameColumn(): string
    {
        return app()->getLocale() === 'bn' ? 'name_bn' : 'name_en';
    }
}
