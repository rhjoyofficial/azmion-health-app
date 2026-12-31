<?php

declare(strict_types=1);

namespace App\Core\Reports;

use Illuminate\Database\Query\Builder;
use LogicException;

/** Counts rows by day of Dhaka and by their parts, or adds a column of them up. For a Number that stands in rows. */
final readonly class RowTally
{
    /**
     * The columns are fixed text of a class, never anything typed.
     *
     * @param  Builder  $rows  one row for each thing, without a time
     * @param  literal-string  $at  the column whose day counts
     * @param  array<string, literal-string>  $columns  Part value => column
     * @param  literal-string|null  $adds  the column that is added up; null counts the rows
     */
    public function __construct(private Builder $rows, private string $at, private array $columns, private ?string $adds = null) {}

    /**
     * @param  list<Part>  $by
     * @param  array<string, string>  $only
     * @return list<Slice>
     */
    public function of(Span $span, array $by = [], array $only = []): array
    {
        $query = $this->rows->clone()->where($this->at, '>=', $span->begins())->where($this->at, '<', $span->ends())
            ->selectRaw($this->adds === null ? 'count(*) AS value' : "coalesce(sum({$this->adds}), 0) AS value");
        foreach ($only as $part => $which) {
            $query->whereRaw("({$this->column(Part::from($part))})::text = ?", [$which]);
        }
        foreach ($by as $part) {
            $column = $this->column($part);
            $query->selectRaw("({$column})::text AS {$part->value}_of")->groupByRaw($column)->orderByRaw("({$column})::text COLLATE \"C\" NULLS LAST");
        }

        return array_values($query->get()->map(static fn (object $row): Slice => new Slice(
            array_combine(array_column($by, 'value'), array_map(static fn (Part $part): ?string => $row->{"{$part->value}_of"}, $by)), (int) $row->value))->all());
    }

    /** @return literal-string */
    private function column(Part $part): string
    {
        return match ($part) {
            Part::Day => "to_char({$this->at} AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM-DD')",
            Part::Month => "to_char({$this->at} AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM')",
            default => $this->columns[$part->value] ?? throw new LogicException("this number does not know its {$part->value}"),
        };
    }
}
