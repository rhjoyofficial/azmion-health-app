<?php

declare(strict_types=1);

use App\Core\Reports\RowPieces;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/* The rows of a report in pieces (plan-WP-24 decision 11): each once, in one order, also where many have the same moment. */

function wp24a_rows(int $many): Builder
{
    return DB::query()->fromRaw("(SELECT '2027-01-15 04:00:00.123456+00'::timestamptz + (n / 3) * interval '1 microsecond' AS at,
        ('01900000-0000-7000-8000-' || lpad(n::text, 12, '0'))::uuid AS id, n FROM generate_series(1, ?) AS n) AS x", [$many]);
}

it('gives every row once and in order, however many a piece holds', function (int $many, int $size): void {
    $seen = array_map(static fn (object $row): int => (int) $row->n, iterator_to_array(RowPieces::of(wp24a_rows($many), $size), false));

    expect($seen)->toBe($many === 0 ? [] : range(1, $many));
})->with([[0, 4], [3, 4], [4, 4], [17, 4], [17, 1]]);

it('asks for no more than a piece at once', function (): void {
    DB::enableQueryLog();
    foreach (RowPieces::of(wp24a_rows(100), 10) as $row) {
        if ((int) $row->n === 11) {
            break;
        }
    }

    expect(DB::getQueryLog())->toHaveCount(2);
});
