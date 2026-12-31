<?php

declare(strict_types=1);

use App\Core\Reports\SmallCells;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * A number so small that one could guess who it is does not leave the house, and cannot be worked out from what does (plan-WP-24
 * decision 9, attacks B1 to B3). Every hidden cell looks the same: a mark "under 5" for one kind and another mark for the next would tell
 * which of the two is the small one.
 */

it('hides a small cell together with the next smallest', function (): void {
    $hidden = SmallCells::in(['skin' => 3, 'heart' => 40, 'eye' => 12], 5);

    expect($hidden->groups)->toBe(['eye', 'skin'])->and($hidden->total)->toBeFalse()
        ->and($hidden->hides('skin'))->toBeTrue()->and($hidden->hides('heart'))->toBeFalse();
});

it('hides nothing where nothing is small, and says none where there is none', function (): void {
    expect(SmallCells::in(['skin' => 5, 'heart' => 40, 'eye' => 0], 5)->groups)->toBe([])
        ->and(SmallCells::in([], 5)->groups)->toBe([])
        ->and(SmallCells::in(['skin' => 1, 'heart' => 1], 1)->groups)->toBe([]);
});

it('hides the sum too when no second cell can stand beside the small one', function (): void {
    $hidden = SmallCells::in(['skin' => 3, 'heart' => 0], 5);

    expect($hidden->groups)->toBe(['skin'])->and($hidden->total)->toBeTrue();
});

it('goes on hiding while the hidden ones together are still small: two of one each would give themselves away', function (): void {
    expect(SmallCells::in(['a' => 1, 'b' => 1, 'c' => 9, 'd' => 50], 5)->groups)->toBe(['a', 'b', 'c'])
        ->and(SmallCells::in(['a' => 1, 'b' => 1], 5)->total)->toBeTrue()
        // Five of one each: together no longer small, and still each one is known.
        ->and(SmallCells::in(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'e' => 1, 'f' => 20], 5)->groups)->toBe(['a', 'b', 'c', 'd', 'e', 'f']);
});

it('hides over several months what is hidden in one of them, or two reports laid on top of each other tell it', function (): void {
    $hidden = SmallCells::overMonths(['2027-01' => ['skin' => 3, 'heart' => 40, 'eye' => 12], '2027-02' => ['skin' => 30, 'heart' => 40, 'eye' => 12]], 5);

    expect($hidden->groups)->toBe(['eye', 'skin'])->and($hidden->total)->toBeFalse()
        ->and(SmallCells::overMonths(['2027-01' => ['skin' => 3], '2027-02' => ['skin' => 30, 'eye' => 9]], 5)->total)->toBeTrue();
});

it('hides whoever stands under a hidden group, and finds the second one under the same group', function (): void {
    $under = ['anna' => 'skin', 'bela' => 'skin', 'chitra' => 'heart', 'dipa' => 'heart', 'esha' => 'eye'];
    // The skin is shown with 53: beside Anna's 3 only Bela can be hidden, never somebody of another field.
    $shown = SmallCells::overMonths(['2027-01' => ['anna' => 3, 'bela' => 50, 'chitra' => 20, 'dipa' => 20, 'esha' => 9]], 5, $under);
    // The skin itself is hidden with 3, and the eye beside it: so are their doctors.
    $within = SmallCells::overMonths(['2027-01' => ['anna' => 3, 'chitra' => 20, 'dipa' => 20, 'esha' => 9]], 5, $under);

    expect($shown->groups)->toBe(['anna', 'bela'])->and($within->groups)->toBe(['anna', 'esha']);
});

/** How many ways there are to fill the hidden cells, as somebody outside would try; it stops at two. */
function wp24a_ways(int $cells, int $sum): int
{
    // Each hidden cell holds at least 1: a cell with nothing in it says 0.
    return match (true) {
        $cells === 0 => $sum === 0 ? 1 : 0,
        $cells === 1 => $sum >= 1 ? 1 : 0,
        default => max(0, $sum - $cells + 1),
    };
}

it('leaves nobody a way to work a hidden number out: 3,000 tables, every single one tried', function (): void {
    $dice = new Randomizer(new Mt19937(24));
    for ($table = 0; $table < 3000; $table++) {
        $cells = [];
        for ($i = $dice->getInt(1, 7); $i > 0; $i--) {
            $cells["g{$i}"] = $dice->getInt(0, 1) === 1 ? $dice->getInt(0, 6) : $dice->getInt(0, 60);
        }
        $hidden = SmallCells::in($cells, 5);
        $said = json_encode($cells);
        foreach ($cells as $group => $count) {
            expect($count >= 1 && $count < 5 && ! $hidden->hides($group))->toBeFalse("{$group} of {$said} is shown")
                ->and($count === 0 && $hidden->hides($group))->toBeFalse("an empty cell of {$said} is hidden");
        }
        if ($hidden->groups !== [] && ! $hidden->total) {
            $sum = array_sum(array_intersect_key($cells, array_flip($hidden->groups)));
            expect(wp24a_ways(count($hidden->groups), $sum))->toBeGreaterThan(1, "the hidden cells of {$said} can be worked out")
                ->and($sum)->toBeGreaterThanOrEqual(5);
        }
        if ($hidden->total) {
            expect(count(array_filter($cells)))->toBe(count($hidden->groups), "the sum of {$said} is hidden beside a cell that is shown");
        }
    }
});
