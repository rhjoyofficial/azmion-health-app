<?php

declare(strict_types=1);

use App\Core\Reports\HidesSmall;
use App\Core\Reports\MonthTable;
use Tests\Support\AccessFixtures;

/* The sums of a report for somebody who may recognise nobody (plan-WP-24 decision 9): what is hidden is not in the row at all. */

beforeEach(fn () => AccessFixtures::boot());

const WP24A_NAMES = ['skin' => 'Skin', 'heart' => 'Heart', 'eye' => 'Eye', '' => 'None'];

/**
 * @param  array<string, array<string, int>>  $counts
 * @param  array<string, array<string, int>>  $money
 */
function wp24a_table(array $counts, array $money, ?string $only = null): MonthTable
{
    $small = app(HidesSmall::class);

    return (new MonthTable('field', WP24A_NAMES, $only))->column('done', $counts, $small->inEachMonth($counts))
        ->column('paid', $money, $small->inEachMonth($counts, array_map(static fn (array $month): array => array_map(static fn (int $taka): bool => $taka !== 0, $month), $money)));
}

it('shows large cells by month and in the order of the names, and leaves out what has nothing', function (): void {
    $table = wp24a_table(['2026-12' => ['heart' => 9, 'skin' => 7], '2026-11' => ['skin' => 6]], ['2026-12' => ['heart' => 900, 'skin' => 700], '2026-11' => ['skin' => 600]]);

    expect($table->rows())->toBe([
        ['month' => '2026-11', 'field' => 'Skin', 'done' => 6, 'paid' => 600],
        ['month' => '2026-12', 'field' => 'Skin', 'done' => 7, 'paid' => 700],
        ['month' => '2026-12', 'field' => 'Heart', 'done' => 9, 'paid' => 900],
    ])->and($table->sums(['done', 'paid']))->toBe(['done' => 22, 'paid' => 2200]);
});

it('leaves out a small cell, its money and the next smallest, and keeps the sum', function (): void {
    $table = wp24a_table(['2026-12' => ['heart' => 9, 'skin' => 7, 'eye' => 2]], ['2026-12' => ['heart' => 900, 'skin' => 700, 'eye' => 200]]);

    expect($table->rows())->toBe([
        ['month' => '2026-12', 'field' => 'Skin'], ['month' => '2026-12', 'field' => 'Heart', 'done' => 9, 'paid' => 900], ['month' => '2026-12', 'field' => 'Eye'],
    ])->and($table->sums(['done', 'paid']))->toBe(['done' => 18, 'paid' => 1800]);
});

it('gives no sum of a month in which it would tell the one small cell', function (): void {
    $table = wp24a_table(['2026-12' => ['eye' => 2], '2026-11' => ['eye' => 8]], ['2026-12' => ['eye' => 200], '2026-11' => ['eye' => 800]]);

    expect($table->rows())->toBe([['month' => '2026-11', 'field' => 'Eye', 'done' => 8, 'paid' => 800], ['month' => '2026-12', 'field' => 'Eye']])
        ->and($table->sums(['done', 'paid']))->toBe([]);
});

it('hides money nobody was counted for, and a second cell with it', function (): void {
    $table = wp24a_table(['2026-12' => ['heart' => 9, 'skin' => 7]], ['2026-12' => ['heart' => 900, 'skin' => 700, '' => -70]]);

    expect($table->rows())->toBe([
        ['month' => '2026-12', 'field' => 'Skin', 'done' => 7], ['month' => '2026-12', 'field' => 'Heart', 'done' => 9, 'paid' => 900], ['month' => '2026-12', 'field' => 'None', 'done' => 0],
    ]);
});

it('says of one group no more than the whole table does', function (): void {
    $counts = ['2026-12' => ['heart' => 9, 'skin' => 7, 'eye' => 2]];

    expect(wp24a_table($counts, $counts, 'skin')->rows())->toBe([['month' => '2026-12', 'field' => 'Skin']])
        ->and(wp24a_table($counts, $counts, 'skin')->sums(['done']))->toBe([])
        ->and(wp24a_table($counts, $counts, 'heart')->sums(['done']))->toBe(['done' => 9]);
});
