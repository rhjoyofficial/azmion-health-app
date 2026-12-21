<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Modules\Admin\Models\CmsEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The order of website entries (plan-WP-09 decision 42a, handed over by plan-WP-10): PATCH /admin/cms/entries/{entry}/order
 * { sort, version }, admin.web_pages.edit, no step-up and no reason (it changes order, not content). The number, 0 to
 * 9999, is written on EVERY language row of the same (kind, slug) in one transaction, so the bn and en lists never
 * disagree, with one audit row; the row version (decision 53, held by the database) of the row the page showed is
 * checked, and each row written gets a new one. Every real write of an entry row makes an open order field stale
 * (publish, schedule, unpublish, the legal flag, the fold): the editor reloads and sets the number again. A saved draft
 * does not (it writes a version row only).
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    ['bn' => $this->bn, 'en' => $this->en] = CmsFixtures::pair('service', 'lab-tests');
});

function cmsOrderSave(mixed $test, CmsEntry $entry, mixed $sort, ?string $version): TestResponse
{
    return $test->patchJson("/admin/cms/entries/{$entry->id}/order", array_filter(['sort' => $sort, 'version' => $version], fn (mixed $v): bool => $v !== null));
}

it('writes the number on both language rows with one audit row, for CE and ADM', function (array $roles): void {
    SettingsFixtures::adminLogin($roles);
    $before = ['bn' => ETag::of('cms_entries', $this->bn->id), 'en' => ETag::of('cms_entries', $this->en->id)];

    cmsOrderSave($this, $this->en, 12, $before['en'])->assertStatus(303);

    expect(DB::table('cms_entries')->where('slug', 'lab-tests')->pluck('sort')->all())->toBe([12, 12])
        ->and(ETag::of('cms_entries', $this->bn->id))->not->toBe($before['bn'])
        ->and(ETag::of('cms_entries', $this->en->id))->not->toBe($before['en'])
        ->and(DB::table('audit_logs')->where('action', 'cms.order_set')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'cms.order_set')->value('subject_id'))->toBe($this->en->id);
})->with(['CE' => [['CE']], 'ADM' => [['ADM']]]);

it('refuses every other login with 403', function (array $roles): void {
    SettingsFixtures::adminLogin($roles, stepUp: true);

    cmsOrderSave($this, $this->en, 12, ETag::of('cms_entries', $this->en->id))->assertForbidden();

    expect(DB::table('cms_entries')->where('slug', 'lab-tests')->pluck('sort')->unique()->all())->toBe([0]);
})->with(['OPS' => [['OPS']], 'ML' => [['ML']], 'FIN' => [['FIN']], 'APR' => [['APR']]]);

it('refuses a stale or missing version as stale_write and changes nothing', function (?string $version): void {
    SettingsFixtures::adminLogin(['CE']);

    cmsOrderSave($this, $this->en, 12, $version)->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(DB::table('cms_entries')->where('slug', 'lab-tests')->pluck('sort')->unique()->all())->toBe([0])
        ->and(DB::table('audit_logs')->where('action', 'cms.order_set')->count())->toBe(0);
})->with([
    'an old version' => 'W/"00000000000000000000000000000000"',
    'no version' => null,
    'an empty version' => '',
]);

it('refuses the second of two saves from one page inside one second (decision 53)', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $page = ETag::of('cms_entries', $this->en->id);

    cmsOrderSave($this, $this->en, 3, $page)->assertStatus(303);
    cmsOrderSave($this, $this->en, 4, $page)->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(DB::table('cms_entries')->where('slug', 'lab-tests')->pluck('sort')->all())->toBe([3, 3]);
});

it('refuses a number that is not an integer from 0 to 9999', function (mixed $sort): void {
    SettingsFixtures::adminLogin(['CE']);

    cmsOrderSave($this, $this->en, $sort, ETag::of('cms_entries', $this->en->id))->assertStatus(422)->assertJsonValidationErrors(['sort']);

    expect(DB::table('cms_entries')->where('slug', 'lab-tests')->pluck('sort')->unique()->all())->toBe([0]);
})->with([
    'a word' => 'seven',
    'a fraction' => 1.5,
    'minus one' => -1,
    'ten thousand' => 10000,
    'nothing' => '',
]);

it('accepts 0 and 9999', function (int $sort): void {
    SettingsFixtures::adminLogin(['CE']);
    cmsOrderSave($this, $this->bn, 5, ETag::of('cms_entries', $this->bn->id))->assertStatus(303);

    cmsOrderSave($this, $this->bn, $sort, ETag::of('cms_entries', $this->bn->id))->assertStatus(303);

    expect(DB::table('cms_entries')->where('slug', 'lab-tests')->pluck('sort')->all())->toBe([$sort, $sort]);
})->with([0, 9999]);

it('refuses an order save from a list loaded before a publish of the entry, and passes after a reload', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $loaded = ETag::of('cms_entries', $this->en->id);
    $this->post("/admin/cms/entries/{$this->en->id}/publish", ['versionId' => CmsFixtures::newest($this->en)->id])->assertStatus(303);

    cmsOrderSave($this, $this->en, 8, $loaded)->assertStatus(409)->assertJsonPath('code', 'stale_write');
    $reloaded = $this->withHeaders(SettingsFixtures::inertia())->get("/admin/cms/entries/{$this->en->id}")->assertOk()->json('props.entry.version');
    cmsOrderSave($this, $this->en, 8, $reloaded)->assertStatus(303);

    expect($reloaded)->not->toBe($loaded)
        ->and(DB::table('cms_entries')->where('slug', 'lab-tests')->pluck('sort')->all())->toBe([8, 8]);
});

it('keeps an open order field good across a saved draft (a draft writes a version row only)', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $loaded = ETag::of('cms_entries', $this->en->id);
    $this->post("/admin/cms/entries/{$this->en->id}/versions", CmsFixtures::saveBody($this->en))->assertStatus(303);

    cmsOrderSave($this, $this->en, 2, $loaded)->assertStatus(303);

    expect(DB::table('cms_entries')->where('slug', 'lab-tests')->pluck('sort')->all())->toBe([2, 2]);
});

it('writes only the rows of the same kind and slug', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    CmsFixtures::pair('post', 'lab-tests');
    CmsFixtures::pair('service', 'home-visit');

    cmsOrderSave($this, $this->bn, 6, ETag::of('cms_entries', $this->bn->id))->assertStatus(303);

    expect(DB::table('cms_entries')->where('sort', 6)->orderBy('locale')->pluck('id')->all())->toBe([$this->bn->id, $this->en->id]);
});
