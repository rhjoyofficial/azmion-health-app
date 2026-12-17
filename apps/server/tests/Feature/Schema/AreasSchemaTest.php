<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Models\Area;
use App\Modules\Booking\Models\Booking;
use App\Modules\Support\Models\Helpline;
use App\Modules\Support\Models\Hospital;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * areas (spec/02 M11) and the area rules of plan-WP-05 decision 2 as amended by R13, migration 2026_12_14_001200:
 * a parent exactly one level up, level / parent / code never change, and the four pending area FKs with the level each
 * column needs (core_area_level_guard). The fifth user, partners.upazila_id, attaches the same guard in its own group.
 */

function areasMissingId(): string
{
    return (string) Str::uuid7();
}

function areasOf(string $level): Area
{
    return Area::factory()->level($level)->create();
}

describe('areas', function (): void {
    it('refuses values outside the spec rules', function (Closure $values, string $constraint): void {
        schemaRefuses(fn () => Area::factory()->create($values()), $constraint);
    })->with([
        'unknown level' => [fn (): array => ['level' => 'city', 'parent_id' => areasOf('district')->id], 'areas_level_check'],
        'a country with a parent' => [fn (): array => ['level' => 'country', 'parent_id' => areasOf('country')->id], 'areas_parent_check'],
        'a division without a parent' => [fn (): array => ['level' => 'division', 'parent_id' => null], 'areas_parent_check'],
        'an empty code' => [fn (): array => ['code' => ' '], 'areas_code_check'],
        'a parent that does not exist' => [fn (): array => ['parent_id' => areasMissingId()], 'areas_parent_id_foreign'],
    ]);

    it('keeps codes unique (BBS geocode)', function (): void {
        Area::factory()->level('country')->create(['code' => 'BD']);

        schemaRefuses(fn () => Area::factory()->level('country')->create(['code' => 'BD']), 'areas_code_unique');
    });

    it('accepts each level under the level just above it', function (): void {
        $union = Area::factory()->level('union')->create();
        $upazila = $union->parent()->sole();
        $district = $upazila->parent()->sole();
        $division = $district->parent()->sole();
        $country = $division->parent()->sole();

        expect([$union->level, $upazila->level, $district->level, $division->level, $country->level])
            ->toBe(['union', 'upazila', 'district', 'division', 'country'])
            ->and($country->parent_id)->toBeNull();
    });

    it('refuses a parent that is not exactly one level up', function (string $level, string $parentLevel): void {
        $parent = areasOf($parentLevel);

        schemaRefuses(
            fn () => Area::factory()->create(['level' => $level, 'parent_id' => $parent->id]),
            "areas: a {$level} must sit under a",
        );
    })->with([
        'district under a country' => ['district', 'country'],
        'upazila under a division' => ['upazila', 'division'],
        'union under a district' => ['union', 'district'],
        'division under a district' => ['division', 'district'],
        'upazila under an upazila' => ['upazila', 'upazila'],
    ]);

    it('never changes level, parent or code; names, coverage and sort may change', function (): void {
        $upazila = areasOf('upazila');
        $otherDistrict = areasOf('district');

        // A refused update leaves the model dirty, so each write starts from a fresh copy.
        schemaRefuses(fn () => $upazila->fresh()?->update(['level' => 'union']), 'areas: level, parent_id and code never change');
        schemaRefuses(fn () => $upazila->fresh()?->update(['parent_id' => $otherDistrict->id]), 'areas: level, parent_id and code never change');
        schemaRefuses(fn () => $upazila->fresh()?->update(['code' => 'T-NEW']), 'areas: level, parent_id and code never change');
        schemaAccepts(fn () => $upazila->fresh()?->update(['name_en' => 'Barguna Sadar', 'name_bn' => 'বরগুনা সদর', 'in_coverage' => true, 'sort' => 4]));

        expect($upazila->fresh()?->in_coverage)->toBeTrue();
    });

    it('cannot remove an area that has children or is named by a person (RESTRICT)', function (): void {
        $upazila = areasOf('upazila');
        $district = $upazila->parent()->sole();
        Person::factory()->create(['upazila_id' => $upazila->id]);

        schemaRefuses(fn () => $district->delete(), 'areas_parent_id_foreign');
        schemaRefuses(fn () => $upazila->delete(), 'persons_upazila_id_foreign');
    });

    it('keeps the indexes the spec asks for', function (): void {
        $indexes = array_column(DB::select("SELECT indexname FROM pg_indexes WHERE tablename = 'areas'"), 'indexname');

        expect($indexes)->toContain('areas_parent_id_index')
            ->and($indexes)->toContain('areas_level_in_coverage_index');
    });
});

describe('the four area columns of earlier work packages', function (): void {
    it('refuses a made-up area now that the FK exists', function (Closure $write, string $constraint): void {
        schemaRefuses($write, $constraint);
    })->with([
        'persons.upazila_id' => [fn () => Person::factory()->create(['upazila_id' => areasMissingId()]), 'persons_upazila_id_foreign'],
        'bookings.upazila_id' => [fn () => Booking::factory()->create(['upazila_id' => areasMissingId()]), 'bookings_upazila_id_foreign'],
        'hospitals.upazila_id' => [fn () => Hospital::factory()->create(['upazila_id' => areasMissingId()]), 'hospitals_upazila_id_foreign'],
        'helplines.area_id' => [fn () => Helpline::factory()->create(['scope' => 'district', 'area_id' => areasMissingId()]), 'helplines_area_id_foreign'],
    ]);

    it('takes only an upazila in the upazila columns', function (Closure $write, string $column): void {
        schemaRefuses($write, "{$column} must name an area of level upazila");
    })->with([
        'person in a district' => [fn () => Person::factory()->create(['upazila_id' => areasOf('district')->id]), 'persons.upazila_id'],
        'person in a union' => [fn () => Person::factory()->create(['upazila_id' => areasOf('union')->id]), 'persons.upazila_id'],
        'booking in a district' => [fn () => Booking::factory()->create(['upazila_id' => areasOf('district')->id]), 'bookings.upazila_id'],
        'hospital in a division' => [fn () => Hospital::factory()->create(['upazila_id' => areasOf('division')->id]), 'hospitals.upazila_id'],
        'person moved to a district' => [fn () => Person::factory()->create()->update(['upazila_id' => areasOf('district')->id]), 'persons.upazila_id'],
    ]);

    it('accepts an upazila in each upazila column', function (): void {
        $upazila = areasOf('upazila');

        schemaAccepts(fn () => Person::factory()->create(['upazila_id' => $upazila->id]));
        schemaAccepts(fn () => Booking::factory()->create(['upazila_id' => $upazila->id]));
        schemaAccepts(fn () => Hospital::factory()->create(['upazila_id' => $upazila->id]));
    });

    it('takes a helpline area of the level its scope names', function (): void {
        $district = areasOf('district');
        $upazila = areasOf('upazila');

        schemaRefuses(fn () => Helpline::factory()->create(['scope' => 'district', 'area_id' => $upazila->id]), 'helplines.area_id must name an area of level district');
        schemaRefuses(fn () => Helpline::factory()->create(['scope' => 'upazila', 'area_id' => $district->id]), 'helplines.area_id must name an area of level upazila');
        schemaAccepts(fn () => Helpline::factory()->create(['scope' => 'district', 'area_id' => $district->id]));
        $helpline = Helpline::factory()->create(['scope' => 'upazila', 'area_id' => $upazila->id]);

        // A change of scope alone is checked too.
        schemaRefuses(fn () => $helpline->update(['scope' => 'district']), 'helplines.area_id must name an area of level district');
    });
});
