<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Settings\Contracts\ScopeTargets;
use App\Core\Settings\ScopeType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The areas a setting override may name (plan-WP-09 decision 6): divisions, districts and upazilas, the levels the
 * database guard accepts. A district or upazila is labelled with its parent ("Savar, Dhaka"), in the request's
 * language. One query per call.
 */
final class AreaScopeTargets implements ScopeTargets
{
    /** The levels `settings_scope_target_guard` accepts for an area override. */
    public const array LEVELS = ['division', 'district', 'upazila'];

    public function scopeTypes(): array
    {
        return [ScopeType::Area];
    }

    public function search(ScopeType $type, string $term, int $limit): array
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $rows = $this->labelled()
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $name) => $name
                ->where('a.name_en', 'ilike', $like)->orWhere('a.name_bn', 'ilike', $like)))
            ->orderBy('a.'.$this->nameColumn())
            ->orderBy('a.id')
            ->limit($limit)
            ->get();

        return array_values(array_map(fn (stdClass $row): array => ['id' => (string) $row->id, 'label' => self::label($row)], $rows->all()));
    }

    public function labels(ScopeType $type, array $ids): array
    {
        $labels = [];
        foreach ($this->labelled()->whereIn('a.id', $ids)->get() as $row) {
            $labels[(string) $row->id] = self::label($row);
        }

        return $labels;
    }

    private function labelled(): Builder
    {
        $name = $this->nameColumn();

        return DB::table('areas as a')
            ->leftJoin('areas as p', 'p.id', '=', 'a.parent_id')
            ->whereIn('a.level', self::LEVELS)
            ->select(['a.id', 'a.level', "a.{$name} as name", "p.{$name} as parent_name"]);
    }

    private function nameColumn(): string
    {
        return app()->getLocale() === 'bn' ? 'name_bn' : 'name_en';
    }

    private static function label(stdClass $row): string
    {
        return $row->level === 'division' || $row->parent_name === null ? (string) $row->name : $row->name.', '.$row->parent_name;
    }
}
