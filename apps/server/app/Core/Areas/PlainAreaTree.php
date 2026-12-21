<?php

declare(strict_types=1);

namespace App\Core\Areas;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * AreaTree straight from the `areas` table: one query a call, nothing held back. The Core default. WP-09 puts its
 * cache in front of this class and is the only other reader of the table.
 */
final class PlainAreaTree implements AreaTree
{
    private const array COLUMNS = ['id', 'parent_id', 'level', 'code', 'name_en', 'name_bn', 'sort', 'in_coverage'];

    public function tree(): array
    {
        // Same order at every level: `sort`, then the English name and the id so equal sorts never shuffle.
        $rows = DB::table('areas')
            ->whereIn('level', ['division', 'district', 'upazila'])
            ->orderBy('sort')->orderBy('name_en')->orderBy('id')
            ->get(self::COLUMNS);

        $byParent = [];
        $divisions = [];
        foreach ($rows as $row) {
            if ($row->level === 'division') {
                $divisions[] = $row;
            } else {
                $byParent[(string) $row->parent_id][] = $row;
            }
        }

        return array_map(fn (stdClass $division): AreaNode => $this->node($division, $byParent), $divisions);
    }

    public function findUpazila(string $id): ?UpazilaPlace
    {
        // A text that is not an id never reaches the database: PostgreSQL would refuse it and, inside a
        // transaction, take the caller's transaction down with it.
        if (! Str::isUuid($id)) {
            return null;
        }

        $columns = [];
        foreach (['upazila', 'district', 'division'] as $alias) {
            foreach (self::COLUMNS as $column) {
                $columns[] = "{$alias}.{$column} as {$alias}_{$column}";
            }
        }

        $row = DB::table('areas as upazila')
            ->join('areas as district', 'district.id', '=', 'upazila.parent_id')
            ->join('areas as division', 'division.id', '=', 'district.parent_id')
            ->where('upazila.id', strtolower($id))
            ->where('upazila.level', 'upazila')
            ->where('district.level', 'district')
            ->where('division.level', 'division')
            ->first($columns);

        if ($row === null) {
            return null;
        }

        $values = (array) $row;
        $part = function (string $alias) use ($values): AreaNode {
            $area = new stdClass;
            foreach (self::COLUMNS as $column) {
                $area->{$column} = $values["{$alias}_{$column}"];
            }

            return $this->node($area, []);
        };

        return new UpazilaPlace($part('upazila'), $part('district'), $part('division'));
    }

    /** @param array<string, list<stdClass>> $byParent the rows below each parent id, already in order */
    private function node(stdClass $row, array $byParent): AreaNode
    {
        return new AreaNode(
            id: (string) $row->id,
            level: (string) $row->level,
            code: (string) $row->code,
            nameEn: (string) $row->name_en,
            nameBn: (string) $row->name_bn,
            sort: (int) $row->sort,
            inCoverage: (bool) $row->in_coverage,
            children: array_map(
                fn (stdClass $child): AreaNode => $this->node($child, $byParent),
                $byParent[(string) $row->id] ?? [],
            ),
        );
    }
}
