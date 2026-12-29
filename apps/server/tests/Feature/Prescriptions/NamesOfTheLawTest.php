<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * The first schedule of the Narcotics Control Act 2018 was read twice, by two readers who did not see each other's list (plan-WP-17,
 * order of work, step 1). The first reading is database/data/never-remote.php, which the migration writes into every database. The
 * second one is tests/Fixtures/prescriptions/names-of-the-law.csv. Both are compared here, each way. Where they differ the picture of
 * the law decides; a difference that stays has its reason below.
 */

/** Names of the second reading that are not forbidden here, with the reason: `name => reason`. */
const LAW_NAMES_NOT_FORBIDDEN = [];

/** Names of the first reading that the second one does not have, with the reason: `name => reason`. */
const LAW_NAMES_ONLY_WE_HAVE = [];

/** @return list<array{class: string, item: string, name: string, condition: string}> */
function secondReading(): array
{
    $lines = file(base_path('tests/Fixtures/prescriptions/names-of-the-law.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    expect(array_shift($lines))->toBe('class,item,name,condition');

    return array_map(static function (string $line): array {
        [$class, $item, $name, $condition] = str_getcsv($line, escape: '');

        return ['class' => (string) $class, 'item' => (string) $item, 'name' => (string) $name, 'condition' => (string) $condition];
    }, $lines);
}

it('forbids every name that the second reader found in the law', function (): void {
    $known = DB::table('ingredients')->pluck('never_remote', 'name')->all()
        + DB::table('ingredient_names as n')->join('ingredients as i', 'i.id', '=', 'n.ingredient_id')->pluck('i.never_remote', 'n.name')->all();
    $free = [];
    foreach (secondReading() as $row) {
        if (($known[$row['name']] ?? null) !== true && ! array_key_exists($row['name'], LAW_NAMES_NOT_FORBIDDEN)) {
            $free[] = "{$row['class']} {$row['item']}: {$row['name']} ({$row['condition']}) ".(array_key_exists($row['name'], $known) ? 'is known and free' : 'is unknown');
        }
    }

    expect(secondReading())->not->toBe([])->and($free)->toBe([]);
});

it('has no name that the second reader did not find, at the same place of the law', function (): void {
    /** @var array{items: list<array{class: string, item: int, names: array<string, list<string>>}>} $ours */
    $ours = require database_path('data/never-remote.php');
    $theirs = [];
    foreach (secondReading() as $row) {
        $theirs[$row['name']][] = $row['class'].' '.$row['item'];
    }
    $alone = [];
    foreach ($ours['items'] as $item) {
        $place = $item['class'].' '.$item['item'];
        foreach ($item['names'] as $name => $others) {
            $places = array_merge(...array_map(static fn (string $one): array => $theirs[$one] ?? [], [(string) $name, ...$others]));
            if (! in_array($place, $places, true) && ! array_key_exists($name, LAW_NAMES_ONLY_WE_HAVE)) {
                $alone[] = "{$place}: {$name}".($places === [] ? '' : ', the second reader has it at '.implode(' and ', $places));
            }
        }
    }

    expect($alone)->toBe([]);
});
