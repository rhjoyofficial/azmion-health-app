<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use Database\Seeders\Admin\AreaSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The area seeder inserts missing codes only and never updates a row (plan-WP-09 decision 23, review R11): an upazila
 * that operations switched off stays off, a rename stays, and re-running moves no row version (spec/08 section 5,
 * "re-running never overwrites a value an admin changed"). The rows it inserts meet decision 22 from the first seed:
 * an upazila is covered, and a district or a division is covered when a covered upazila is seeded below it.
 */

/** @return array<string, object{id: string, level: string, name_en: string, name_bn: string, in_coverage: bool, sort: int}> */
function areaSeederRows(): array
{
    return DB::table('areas')->get(['id', 'code', 'level', 'name_en', 'name_bn', 'in_coverage', 'sort'])->keyBy('code')->all();
}

it('seeds the tree with coverage that meets decision 22: upazilas on, their district and division on, the country off', function (): void {
    (new AreaSeeder)->run();
    $rows = areaSeederRows();

    expect(array_keys($rows))->toEqualCanonicalizing(array_keys(AreaSeeder::AREAS))
        ->and($rows['BD']->in_coverage)->toBeFalse()
        ->and($rows['10']->in_coverage)->toBeTrue()
        ->and($rows['1004']->in_coverage)->toBeTrue()
        ->and(collect($rows)->where('level', 'upazila')->every(fn (object $row): bool => $row->in_coverage === true))->toBeTrue();
});

it('keeps an upazila that operations switched off and renamed, and its sort, on the next run', function (): void {
    (new AreaSeeder)->run();
    DB::table('areas')->where('code', '100447')->update(['in_coverage' => false, 'name_en' => 'Betagi (ops)', 'name_bn' => 'বেতাগী (অপারেশন)', 'sort' => 9]);

    (new AreaSeeder)->run();
    $row = areaSeederRows()['100447'];

    expect([$row->in_coverage, $row->name_en, $row->name_bn, $row->sort])->toBe([false, 'Betagi (ops)', 'বেতাগী (অপারেশন)', 9]);
});

it('writes nothing on a run over a complete tree: no row version moves', function (): void {
    (new AreaSeeder)->run();
    $before = collect(areaSeederRows())->map(fn (object $row): ?string => ETag::of('areas', $row->id))->all();

    (new AreaSeeder)->run();

    expect(collect(areaSeederRows())->map(fn (object $row): ?string => ETag::of('areas', $row->id))->all())->toBe($before);
});

it('puts back a code that is missing, below its existing parent', function (): void {
    (new AreaSeeder)->run();
    DB::table('areas')->where('code', 'SAMPLE-100490')->delete();

    (new AreaSeeder)->run();
    $rows = areaSeederRows();

    expect($rows)->toHaveKey('SAMPLE-100490')
        ->and(DB::table('areas')->where('code', 'SAMPLE-100490')->value('parent_id'))->toBe($rows['1004']->id)
        ->and($rows['SAMPLE-100490']->in_coverage)->toBeTrue()
        ->and(DB::table('areas')->count())->toBe(count(AreaSeeder::AREAS));
});
