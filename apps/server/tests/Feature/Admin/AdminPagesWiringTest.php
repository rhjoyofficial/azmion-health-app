<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Models\CmsTopic;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\CmsFixtures;
use Tests\Support\RuleSetFixtures;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 step 4 "wire F's pages to the controllers": every WP-09 Inertia page requested through its REAL route,
 * in a state that fills its lists, and checked against the props contract resources/js/types/admin-pages.d.ts (the
 * arbiter): the component name, the page file under resources/js/pages, and the prop keys of the page type and of
 * every nested object the contract spells out (rows, actions, write, definition, ...). A missing or an extra key fails.
 * Shared props (SharedPropsTest pins that set) are left out, unless the page type names one itself.
 */

const ADMIN_WIRING_SHARED_PROPS = ['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem'];

/** Every component this file visits; the contract may list no page this file does not visit. */
const ADMIN_WIRING_COMPONENTS = [
    'admin/settings/index', 'admin/settings/show', 'admin/settings/history', 'admin/brand/index', 'admin/brand/history',
    'admin/areas/index', 'admin/rule-data/index', 'admin/rule-data/show', 'admin/rule-data/diff', 'admin/roles/index',
    'admin/roles/show', 'admin/staff/index', 'admin/staff/show', 'admin/staff/approvals', 'admin/cms/index',
    'admin/cms/edit', 'admin/cms/topics', 'admin/history',
];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM', 'ML']);
    AccessFixtures::profile($this->admin, 'Sample Admin');
});

/**
 * Visit $url as an Inertia page, check it is $component with a page file, and that its own props match the contract.
 *
 * @return array<string, mixed> the page's own props
 */
function adminWiringPage(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $test->flushHeaders();
    $response->assertOk();
    expect($response->json('component'))->toBe($component)
        ->and(is_file(resource_path("js/pages/{$component}.tsx")))->toBeTrue("no page file for {$component}");

    $shared = array_filter(ADMIN_WIRING_SHARED_PROPS, fn (string $key): bool => ! AdminPagesContract::declares($component, $key));
    $own = array_diff_key((array) $response->json('props'), array_flip($shared));
    expect(AdminPagesContract::mismatches($component, $own))->toBe([], "{$url} ({$component})");

    return $own;
}

it('reads every page type of the contract and rejects a missing, an extra or a nested key', function (): void {
    expect(array_keys(AdminPagesContract::components()))->toEqualCanonicalizing(ADMIN_WIRING_COMPONENTS)
        ->and(AdminPagesContract::typeMismatches('RecordHistoryPageProps', [
            'subject' => ['type' => 'role', 'label' => 'x'],
            'history' => ['data' => [['id' => 'a']], 'meta' => [], 'links' => []],
            'actions' => [],
            'extra' => 1,
        ]))->toContain(
            'RecordHistoryPageProps.history.data[0]: missing occurred_at',
            'RecordHistoryPageProps.actions: missing back',
            'RecordHistoryPageProps: extra extra',
        )
        ->and(AdminPagesContract::typeMismatches('RoleShowPageProps', ['role' => ['basedOn' => ['id' => 'a', 'code' => 'B', 'nameBn' => 'x', 'nameEn' => 'y', 'other' => 1]]]))
        ->toContain('RoleShowPageProps.role.basedOn: extra other');
});

it('the settings list, one setting and its history', function (): void {
    app(SettingsService::class)->asSystem()->set('payments.platform_fee_bp', 2100, SettingScope::global(), 'Seeded for the wiring test');

    $list = adminWiringPage($this, '/admin/settings', 'admin/settings/index');
    adminWiringPage($this, '/admin/settings/payments.platform_fee_bp', 'admin/settings/show');
    $history = adminWiringPage($this, '/admin/settings/payments.platform_fee_bp/history', 'admin/settings/history');

    expect($list['settings']['data'])->not->toBe([])
        ->and($history['history']['data'])->not->toBe([]);
});

it('the brand page and its history', function (): void {
    app(SettingsService::class)->asSystem()->set('brand.support_phone', '09611-123456', SettingScope::global(), 'Seeded for the wiring test');

    adminWiringPage($this, '/admin/brand', 'admin/brand/index');
    $history = adminWiringPage($this, '/admin/brand/history', 'admin/brand/history');

    expect($history['history']['data'])->not->toBe([]);
});

it('the coverage areas, the top level and the children of a division', function (): void {
    $division = Area::query()->where('level', 'division')->firstOrFail();

    $top = adminWiringPage($this, '/admin/areas', 'admin/areas/index');
    $children = adminWiringPage($this, "/admin/areas/{$division->id}/children", 'admin/areas/index');

    expect($top['nodes'])->not->toBe([])->and($children['nodes'])->not->toBe([]);
});

it('the rule data versions of a kind, one version with entries, and its diff', function (): void {
    $set = RuleSetFixtures::draft(RuleSetKind::Helplines, $this->admin->id);
    RuleSetFixtures::entry(RuleSetKind::Helplines, $set);

    $index = adminWiringPage($this, '/admin/rule-data/helplines', 'admin/rule-data/index');
    $show = adminWiringPage($this, "/admin/rule-data/helplines/{$set}", 'admin/rule-data/show');
    adminWiringPage($this, "/admin/rule-data/helplines/{$set}/diff", 'admin/rule-data/diff');

    expect($index['versions']['data'])->not->toBe([])->and($show['entries']['data'])->not->toBe([]);
});

it('the roles list and one role', function (): void {
    $roles = adminWiringPage($this, '/admin/roles', 'admin/roles/index');
    $role = adminWiringPage($this, '/admin/roles/'.AccessFixtures::role('OPS')->id, 'admin/roles/show');

    expect($roles['roles']['data'])->not->toBe([])->and($role['permissions'])->not->toBe([]);
});

it('the staff list, one staff account and the changes that wait for a second admin', function (): void {
    $staff = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $target = AccessFixtures::staff(['ADM'], 'Target Admin');
    $target->forceFill(['phone_enc' => '+8801711111111', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801711111111')])->save();
    AccessFixtures::staff(['ADM'], 'Second Admin');
    $this->postJson("/admin/staff/{$target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])->assertStatus(303);

    $list = adminWiringPage($this, '/admin/staff?limit=100', 'admin/staff/index');
    adminWiringPage($this, "/admin/staff/{$staff->id}", 'admin/staff/show');
    $approvals = adminWiringPage($this, '/admin/staff-approvals', 'admin/staff/approvals');

    expect($list['staff']['data'])->not->toBe([])->and($approvals['approvals']['data'])->not->toBe([]);
});

it('the website pages, the blog and the editor of one entry', function (): void {
    $pair = CmsFixtures::pair('page', 'about-us');
    CmsFixtures::publish($pair['en'], CmsFixtures::newest($pair['en']));
    CmsFixtures::pair('post', 'health-tips');

    $pages = adminWiringPage($this, '/admin/cms/pages', 'admin/cms/index');
    $posts = adminWiringPage($this, '/admin/cms/posts', 'admin/cms/index');
    adminWiringPage($this, "/admin/cms/entries/{$pair['en']->id}", 'admin/cms/edit');

    expect($pages['entries']['data'])->not->toBe([])->and($posts['entries']['data'])->not->toBe([]);
});

it('the blog topics, and the editor of a post with the topics to pick from (plan-WP-10 decision 22a)', function (): void {
    $topic = CmsTopic::factory()->create();
    $post = CmsFixtures::entry('post', 'health-tips');
    DB::table('cms_entry_topics')->insert(['entry_id' => $post->id, 'topic_id' => $topic->id, 'position' => 1]);

    $list = adminWiringPage($this, '/admin/cms/topics', 'admin/cms/topics');
    $edit = adminWiringPage($this, "/admin/cms/entries/{$post->id}", 'admin/cms/edit');

    expect($list['topics']['data'])->toHaveCount(1)
        ->and($edit['topics']['chosen'])->toBe([$topic->id])
        ->and($edit['topics']['options'])->toHaveCount(1);
});

it('the record history page of each record type', function (): void {
    $role = AccessFixtures::role('OPS');
    app(AuditLogger::class)->audit('role.permissions_changed', $role, [], ['added' => ['x']], 'Wiring test');
    $staff = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $set = RuleSetFixtures::draft(RuleSetKind::Helplines, $this->admin->id);
    $area = Area::query()->where('level', 'upazila')->firstOrFail();
    $entry = CmsFixtures::entry('page', 'about-us');

    $history = adminWiringPage($this, "/admin/roles/{$role->id}/history", 'admin/history');
    foreach ([
        "/admin/staff/{$staff->id}/history",
        "/admin/rule-data/helplines/{$set}/history",
        "/admin/areas/{$area->id}/history",
        "/admin/cms/entries/{$entry->id}/history",
    ] as $url) {
        adminWiringPage($this, $url, 'admin/history');
    }

    expect($history['history']['data'])->toHaveCount(1);
});
