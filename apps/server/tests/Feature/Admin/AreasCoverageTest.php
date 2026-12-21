<?php

declare(strict_types=1);

use App\Core\Areas\AreaTree;
use App\Core\Http\ETag;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Actions\CheckCoverage;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Support\CachedAreaTree;
use App\Modules\Services\Models\Partner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Coverage areas on AD-34 (plan-WP-09 decisions 22, 23 without the import, 24 and 53; the routes table). Coverage
 * lives on upazilas: switching a district or a division is one bulk Action over every upazila below, and the stored
 * flag of a district or a division is kept equal to "an upazila below is covered". Every row the Action writes moves
 * its row version; an old version is the one stale_write answer. Names and order are edited with a reason; level,
 * parent and code never change. An area in use is never deleted (409 area_in_use). OPS and ADM only. The import is
 * AreasImportTest; the cache with real commits is AreasCacheCommittedTest; the races are Wp09RaceTest (Content).
 */

const AREAS_NODE_KEYS = ['id', 'code', 'level', 'nameBn', 'nameEn', 'sort', 'inCoverage', 'childCount', 'coveredChildCount',
    'version', 'childrenUrl', 'updateUrl', 'deleteUrl', 'historyUrl'];

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    $this->tree = ContentFixtures::tree();
});

/** @return array{area_id: string, in_coverage: bool, version: string} */
function areasChange(Area $area, bool $on): array
{
    return ['area_id' => $area->id, 'in_coverage' => $on, 'version' => (string) ETag::of('areas', $area->id)];
}

/** @param list<array{area_id: string, in_coverage: bool, version: string}> $changes */
function areasSave(mixed $test, array $changes, string $reason = 'Ops plan for December'): TestResponse
{
    return $test->putJson('/admin/areas/coverage', ['changes' => $changes, 'reason' => $reason]);
}

/** @return list<array{action: string, subject_id: string, before: mixed, after: mixed, reason: ?string}> */
function areasAudit(string $action): array
{
    return DB::table('audit_logs')->where('action', $action)->orderBy('subject_id')
        ->get(['action', 'subject_id', 'before', 'after', 'reason'])
        ->map(fn (object $row): array => [
            'action' => $row->action, 'subject_id' => $row->subject_id,
            'before' => json_decode((string) $row->before, true), 'after' => json_decode((string) $row->after, true), 'reason' => $row->reason,
        ])->all();
}

it('binds the cached reader to Core AreaTree, and CheckCoverage answers for upazilas only', function (): void {
    [$amtali] = $this->tree['upazilas'];
    $off = Area::factory()->level('upazila')->create(['parent_id' => $this->tree['districts'][1]->id, 'in_coverage' => false]);

    expect(app(AreaTree::class))->toBeInstanceOf(CachedAreaTree::class)
        ->and(app(AreaTree::class))->toBe(app(CachedAreaTree::class))
        ->and(app(CheckCoverage::class)->covers($amtali->id))->toBeTrue()
        ->and(app(CheckCoverage::class)->covers(strtoupper($amtali->id)))->toBeTrue()
        ->and(app(CheckCoverage::class)->covers($off->id))->toBeFalse()
        ->and(app(CheckCoverage::class)->covers($this->tree['districts'][0]->id))->toBeFalse()
        ->and(app(CheckCoverage::class)->covers((string) Str::uuid7()))->toBeFalse()
        ->and(app(CheckCoverage::class)->covers('not an id'))->toBeFalse();
});

it('shows the divisions, then the children of one area, with the node shape of the contract', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    [$barguna] = $this->tree['districts'];
    $division = $this->tree['division'];

    $top = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/areas');
    $top->assertOk();
    expect($top->json('component'))->toBe('admin/areas/index');
    $props = $top->json('props');
    $node = collect($props['nodes'])->firstWhere('id', $division->id);

    expect($props['parent'])->toBeNull()
        ->and($props['actions']['coverage'])->toEndWith('/admin/areas/coverage')
        ->and($props['actions']['import'])->toEndWith('/admin/areas/import')
        ->and(collect($props['nodes'])->pluck('level')->unique()->all())->toBe(['division'])
        ->and(array_keys($node))->toEqualCanonicalizing(AREAS_NODE_KEYS)
        ->and($node)->toMatchArray([
            'code' => 'T-10', 'level' => 'division', 'nameBn' => 'বরিশাল', 'nameEn' => 'Barishal', 'sort' => 1,
            'inCoverage' => true, 'childCount' => 2, 'coveredChildCount' => 2, 'version' => ETag::of('areas', $division->id),
        ])
        ->and($node['childrenUrl'])->toEndWith("/admin/areas/{$division->id}/children")
        ->and($node['updateUrl'])->toEndWith("/admin/areas/{$division->id}")
        ->and($node['deleteUrl'])->toEndWith("/admin/areas/{$division->id}")
        ->and($node['historyUrl'])->toEndWith("/admin/areas/{$division->id}/history");

    $children = $this->withHeaders(SettingsFixtures::inertia())->get("/admin/areas/{$barguna->id}/children")->assertOk()->json('props');
    $upazila = $children['nodes'][0];

    expect($children['parent'])->toBe(['id' => $barguna->id, 'nameBn' => 'বরগুনা', 'nameEn' => 'Barguna', 'level' => 'district'])
        ->and(collect($children['nodes'])->pluck('nameEn')->all())->toBe(['Amtali', 'Barguna Sadar', 'Betagi'])
        ->and($upazila['childrenUrl'])->toBeNull()
        ->and($upazila['childCount'])->toBe(0);
});

it('answers 404 for the children of an upazila or an unknown area', function (): void {
    SettingsFixtures::adminLogin(['OPS']);

    $this->get("/admin/areas/{$this->tree['other']->id}/children")->assertNotFound();
    $this->get('/admin/areas/'.Str::uuid7().'/children')->assertNotFound();
    $this->get('/admin/areas/not-an-id/children')->assertNotFound();
});

it('opens AD-34 to OPS and ADM only, and sends a guest to sign in', function (array $roles, int $status): void {
    SettingsFixtures::adminLogin($roles);

    $this->get('/admin/areas')->assertStatus($status);
    $this->put('/admin/areas/coverage', ['changes' => [areasChange($this->tree['other'], false)], 'reason' => 'x'])
        ->assertStatus($status === 200 ? 303 : 403);
})->with([
    'OPS' => [['OPS'], 200],
    'ADM' => [['ADM'], 200],
    'CE' => [['CE'], 403],
    'FIN' => [['FIN'], 403],
    'ML' => [['ML'], 403],
]);

it('sends a guest to sign in', function (): void {
    $this->get('/admin/areas')->assertRedirect();
    expect(ContentFixtures::covered($this->tree['other']))->toBeTrue();
});

it('switches a district off over every upazila below it, keeps the division on, one audit row per area changed', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    [$barguna, $second] = $this->tree['districts'];
    $before = ['division' => ETag::of('areas', $this->tree['division']->id), 'second' => ETag::of('areas', $second->id), 'other' => ETag::of('areas', $this->tree['other']->id)];

    areasSave($this, [areasChange($barguna, false)])->assertStatus(303);

    $changed = [$barguna->id, ...array_map(fn (Area $a): string => $a->id, $this->tree['upazilas'])];
    $audit = areasAudit('area.coverage_changed');

    expect(array_map(fn (Area $a): bool => ContentFixtures::covered($a), $this->tree['upazilas']))->toBe([false, false, false])
        ->and(ContentFixtures::covered($barguna))->toBeFalse()
        ->and(ContentFixtures::covered($this->tree['division']))->toBeTrue()
        ->and(ContentFixtures::covered($this->tree['other']))->toBeTrue()
        ->and(collect($audit)->pluck('subject_id')->sort()->values()->all())->toBe(collect($changed)->map(fn (string $id): string => strtolower($id))->sort()->values()->all())
        ->and(collect($audit)->every(fn (array $row): bool => $row['before'] === ['in_coverage' => true] && $row['after'] === ['in_coverage' => false] && $row['reason'] === 'Ops plan for December'))->toBeTrue()
        // Rows the switch did not change keep their version; every changed row's version moved.
        ->and(ETag::of('areas', $this->tree['division']->id))->toBe($before['division'])
        ->and(ETag::of('areas', $second->id))->toBe($before['second'])
        ->and(ETag::of('areas', $this->tree['other']->id))->toBe($before['other']);
});

it('switches a whole division off, and turning one upazila on lights its district and division again', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    $division = $this->tree['division'];

    areasSave($this, [areasChange($division, false)])->assertStatus(303);

    expect(DB::table('areas')->whereIn('level', ['division', 'district', 'upazila'])->where('code', 'like', 'T-%')->where('in_coverage', true)->count())->toBe(0)
        ->and(count(areasAudit('area.coverage_changed')))->toBe(7);

    [$amtali] = $this->tree['upazilas'];
    areasSave($this, [areasChange($amtali->refresh(), true)])->assertStatus(303);

    expect(ContentFixtures::covered($amtali))->toBeTrue()
        ->and(ContentFixtures::covered($this->tree['districts'][0]))->toBeTrue()
        ->and(ContentFixtures::covered($division))->toBeTrue()
        ->and(ContentFixtures::covered($this->tree['districts'][1]))->toBeFalse()
        ->and(ContentFixtures::covered($this->tree['upazilas'][1]))->toBeFalse();
});

it('turns one upazila off and leaves its district on while another upazila below is covered', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    [$amtali, $sadar] = $this->tree['upazilas'];

    areasSave($this, [areasChange($amtali, false)])->assertStatus(303);

    expect(ContentFixtures::covered($amtali))->toBeFalse()
        ->and(ContentFixtures::covered($sadar))->toBeTrue()
        ->and(ContentFixtures::covered($this->tree['districts'][0]))->toBeTrue()
        ->and(collect(areasAudit('area.coverage_changed'))->pluck('subject_id')->all())->toBe([strtolower($amtali->id)]);
});

it('lets the more exact switch win when one save names a district and an upazila below it', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    [$barguna] = $this->tree['districts'];
    [$amtali, $sadar, $betagi] = $this->tree['upazilas'];

    areasSave($this, [areasChange($amtali, true), areasChange($barguna, false)])->assertStatus(303);

    expect([ContentFixtures::covered($amtali), ContentFixtures::covered($sadar), ContentFixtures::covered($betagi)])->toBe([true, false, false])
        ->and(ContentFixtures::covered($barguna))->toBeTrue();
});

it('writes nothing for a switch that is already in that state', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    $version = ETag::of('areas', $this->tree['other']->id);

    areasSave($this, [areasChange($this->tree['other'], true)])->assertStatus(303);

    expect(areasAudit('area.coverage_changed'))->toBe([])
        ->and(ETag::of('areas', $this->tree['other']->id))->toBe($version);
});

it('refuses a coverage save from an old page as stale_write and changes nothing', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    [$amtali, $sadar] = $this->tree['upazilas'];
    $old = areasChange($amtali, false);
    areasSave($this, [$old])->assertStatus(303);

    // The second page still holds the first version of Amtali: the whole save is refused, Sadar stays on.
    areasSave($this, [areasChange($sadar, false), ['area_id' => $amtali->id, 'in_coverage' => true, 'version' => $old['version']]])
        ->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(ContentFixtures::covered($sadar))->toBeTrue()
        ->and(ContentFixtures::covered($amtali))->toBeFalse();
});

it('refuses a missing or empty version as stale_write', function (): void {
    SettingsFixtures::adminLogin(['OPS']);

    areasSave($this, [['area_id' => $this->tree['other']->id, 'in_coverage' => false, 'version' => '']])->assertStatus(422);
    areasSave($this, [['area_id' => $this->tree['other']->id, 'in_coverage' => false, 'version' => str_repeat('0', 32)]])
        ->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(ContentFixtures::covered($this->tree['other']))->toBeTrue();
});

it('refuses a save without a reason, with more than 500 changes, or naming an area that is not a division, district or upazila', function (Closure $body, string $field): void {
    SettingsFixtures::adminLogin(['OPS']);

    $this->putJson('/admin/areas/coverage', $body($this->tree))->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(ContentFixtures::covered($this->tree['other']))->toBeTrue()
        ->and(areasAudit('area.coverage_changed'))->toBe([]);
})->with([
    'no reason' => [fn (array $tree): array => ['changes' => [areasChange($tree['other'], false)], 'reason' => '  '], 'reason'],
    'reason above 500' => [fn (array $tree): array => ['changes' => [areasChange($tree['other'], false)], 'reason' => str_repeat('a', 501)], 'reason'],
    'no changes' => [fn (array $tree): array => ['changes' => [], 'reason' => 'x'], 'changes'],
    '501 changes' => [fn (array $tree): array => ['changes' => array_fill(0, 501, areasChange($tree['other'], false)), 'reason' => 'x'], 'changes'],
    'not a bool' => [fn (array $tree): array => ['changes' => [['area_id' => $tree['other']->id, 'in_coverage' => 'yes', 'version' => 'x']], 'reason' => 'x'], 'changes.0.in_coverage'],
    'not an id' => [fn (array $tree): array => ['changes' => [['area_id' => 'x', 'in_coverage' => false, 'version' => 'x']], 'reason' => 'x'], 'changes.0.area_id'],
    'unknown area' => [fn (array $tree): array => ['changes' => [['area_id' => (string) Str::uuid7(), 'in_coverage' => false, 'version' => str_repeat('0', 32)]], 'reason' => 'x'], 'changes.0.area_id'],
    'a country' => [fn (array $tree): array => ['changes' => [areasChange($tree['division']->parent()->firstOrFail(), false)], 'reason' => 'x'], 'changes.0.area_id'],
    'the same area twice' => [fn (array $tree): array => ['changes' => [areasChange($tree['other'], false), areasChange($tree['other'], true)], 'reason' => 'x'], 'changes'],
]);

it('serves the new coverage through the bound reader and CheckCoverage right after the save', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    $other = $this->tree['other'];
    expect(app(CheckCoverage::class)->covers($other->id))->toBeTrue();

    areasSave($this, [areasChange($other, false)])->assertStatus(303);

    $place = app(AreaTree::class)->findUpazila($other->id);
    expect(app(CheckCoverage::class)->covers($other->id))->toBeFalse()
        ->and($place?->upazila->inCoverage)->toBeFalse()
        ->and($place?->district->inCoverage)->toBeFalse();
});

it('renames an area and changes its order with a reason; level, parent and code never change', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    $other = $this->tree['other'];

    $this->patchJson("/admin/areas/{$other->id}", [
        'nameBn' => ' আগৈলঝাড়া উপজেলা ', 'nameEn' => 'Agailjhara Upazila', 'sort' => 7, 'version' => ETag::of('areas', $other->id),
        'reason' => 'BBS spelling', 'code' => 'HACK', 'level' => 'district', 'parent_id' => $this->tree['division']->id,
    ])->assertStatus(303);

    $row = DB::table('areas')->where('id', $other->id)->first();
    $audit = areasAudit('area.updated');

    expect([$row->name_bn, $row->name_en, $row->sort, $row->code, $row->level, $row->parent_id])
        ->toBe(['আগৈলঝাড়া উপজেলা', 'Agailjhara Upazila', 7, 'T-100602', 'upazila', $this->tree['districts'][1]->id])
        ->and($audit)->toHaveCount(1)
        // audit_logs before/after are jsonb, which hands keys back in its own order: compare key-sorted, still strict.
        ->and(collect($audit[0]['before'])->sortKeys()->all())->toBe(['name_bn' => 'আগৈলঝাড়া', 'name_en' => 'Agailjhara', 'sort' => 1])
        ->and(collect($audit[0]['after'])->sortKeys()->all())->toBe(['name_bn' => 'আগৈলঝাড়া উপজেলা', 'name_en' => 'Agailjhara Upazila', 'sort' => 7])
        ->and($audit[0]['reason'])->toBe('BBS spelling')
        ->and(app(AreaTree::class)->findUpazila($other->id)?->upazila->nameEn)->toBe('Agailjhara Upazila');
});

it('refuses the second of two saves of one area inside one second as stale_write (decision 53)', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    $other = $this->tree['other'];
    $page = ETag::of('areas', $other->id);
    $body = ['nameBn' => 'এক', 'nameEn' => 'One', 'sort' => 1, 'version' => $page, 'reason' => 'First'];

    $this->patchJson("/admin/areas/{$other->id}", $body)->assertStatus(303);
    $this->patchJson("/admin/areas/{$other->id}", ['nameEn' => 'Two', 'reason' => 'Second'] + $body)
        ->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(DB::table('areas')->where('id', $other->id)->value('name_en'))->toBe('One');
});

it('sends an Inertia form that is stale back to its page with the words (decision 53)', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    $other = $this->tree['other'];

    $this->withHeaders(SettingsFixtures::inertia('/admin/areas'))
        ->patch("/admin/areas/{$other->id}", ['nameBn' => 'এক', 'nameEn' => 'One', 'sort' => 1, 'version' => str_repeat('0', 32), 'reason' => 'x'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Redirect', url('/admin/areas'));
});

it('refuses a rename with empty names, control characters, a long name or an order outside 0 to 9999', function (array $change, string $field): void {
    SettingsFixtures::adminLogin(['OPS']);
    $other = $this->tree['other'];

    $this->patchJson("/admin/areas/{$other->id}", $change + [
        'nameBn' => 'নাম', 'nameEn' => 'Name', 'sort' => 1, 'version' => ETag::of('areas', $other->id), 'reason' => 'x',
    ])->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(DB::table('areas')->where('id', $other->id)->value('name_en'))->toBe('Agailjhara');
})->with([
    'empty English' => [['nameEn' => ' '], 'nameEn'],
    'empty Bangla' => [['nameBn' => ''], 'nameBn'],
    'a control character' => [['nameEn' => "Name\u{0007}"], 'nameEn'],
    'above 100' => [['nameBn' => str_repeat('ক', 101)], 'nameBn'],
    'order below 0' => [['sort' => -1], 'sort'],
    'order above 9999' => [['sort' => 10000], 'sort'],
    'no reason' => [['reason' => ''], 'reason'],
]);

it('deletes an area nothing uses, with a reason and an audit row', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    $spare = Area::factory()->level('upazila')->create(['parent_id' => $this->tree['districts'][1]->id]);

    $this->deleteJson("/admin/areas/{$spare->id}", ['reason' => 'Typed by mistake'])->assertStatus(303);

    $audit = areasAudit('area.deleted');
    expect(DB::table('areas')->where('id', $spare->id)->exists())->toBeFalse()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]['subject_id'])->toBe(strtolower($spare->id))
        ->and($audit[0]['reason'])->toBe('Typed by mistake');
});

it('never deletes an area in use: a patient, a partner, a setting, an area below it (409 area_in_use)', function (Closure $use): void {
    SettingsFixtures::adminLogin(['OPS']);
    $area = $use($this->tree);

    $this->deleteJson("/admin/areas/{$area->id}", ['reason' => 'Clean up'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'area_in_use')
        ->assertJsonPath('detail', Words::get('admin_areas.error.in_use'));

    expect(DB::table('areas')->where('id', $area->id)->exists())->toBeTrue()
        ->and(areasAudit('area.deleted'))->toBe([]);
})->with([
    'a patient lives there' => [function (array $tree): Area {
        Person::factory()->create(['upazila_id' => $tree['other']->id]);

        return $tree['other'];
    }],
    'a partner serves it' => [function (array $tree): Area {
        Partner::factory()->create(['areas_served' => [$tree['other']->id]]);

        return $tree['other'];
    }],
    'a setting names it' => [function (array $tree): Area {
        SettingsFixtures::definition(SettingsFixtures::KEY);
        app(SettingsService::class)->asSystem()->set(SettingsFixtures::KEY, 5, SettingScope::area($tree['other']->id), 'Area override');

        return $tree['other'];
    }],
    'areas sit below it' => [fn (array $tree): Area => $tree['districts'][1]],
]);

it('answers an Inertia delete of an area in use with the words on the page', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    Person::factory()->create(['upazila_id' => $this->tree['other']->id]);

    $this->withHeaders(SettingsFixtures::inertia('/admin/areas'))
        ->delete("/admin/areas/{$this->tree['other']->id}", ['reason' => 'Clean up'])
        ->assertRedirect()
        ->assertSessionHasErrors(['area' => Words::get('admin_areas.error.in_use')]);
});

it('refuses a delete without a reason', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    $spare = Area::factory()->level('upazila')->create(['parent_id' => $this->tree['districts'][1]->id]);

    $this->deleteJson("/admin/areas/{$spare->id}", ['reason' => ''])->assertStatus(422)->assertJsonValidationErrors(['reason']);

    expect(DB::table('areas')->where('id', $spare->id)->exists())->toBeTrue();
});

it('has the area words in both languages', function (): void {
    foreach (['bn', 'en'] as $locale) {
        app()->setLocale($locale);
        expect(Words::get('admin_areas.error.in_use'))->not->toBe('admin_areas.error.in_use');
    }
});
