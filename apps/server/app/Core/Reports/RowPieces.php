<?php

declare(strict_types=1);

namespace App\Core\Reports;

use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reads the rows of a report a thousand at a time, each piece beginning after the last row of the one before (plan-WP-24 decision 11): a
 * long report never stands in memory as a whole, and no piece reads over what was already given.
 */
final class RowPieces
{
    private const int SIZE = 1000;

    /**
     * @param  Builder  $rows  with a column `at` (a moment) and a column `id` (a uuid): the order of the rows
     * @return Generator<int, object>
     */
    public static function of(Builder $rows, int $size = self::SIZE): Generator
    {
        $last = null;
        do {
            $piece = DB::query()->fromSub($rows, 'r')->orderBy('r.at')->orderBy('r.id')->limit($size)
                ->when($last !== null, static fn (Builder $query): Builder => $query->whereRaw('(r.at, r.id) > (?::timestamptz, ?::uuid)', [$last->at ?? null, $last->id ?? null]))
                ->get();
            foreach ($piece as $row) {
                yield $last = $row;
            }
        } while ($piece->count() === $size);
    }
}
