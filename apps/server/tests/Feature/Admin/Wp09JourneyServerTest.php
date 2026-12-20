<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\BrandTokens;
use App\Modules\Admin\Models\Area;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CmsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 step 5, the server side of the Chromium journeys (resources/js/pages/admin-journeys.browser.test.tsx and
 * admin-stale-save.browser.test.tsx) where no route test proved it yet: each test walks the same journey through the
 * real routes, the real database and the TestClock. The rest of the journeys point to their existing tests
 * (evidence/wp-09/screens.md, section "Journeys").
 */

describe('settings, brand and content (journeys 3, 8, 14)', function (): void {
    beforeEach(function (): void {
        $this->clock = SettingsFixtures::bootRoutes();
    });

    it('journey 3: ADM adds an area override through the editor and removes it again', function (): void {
        $district = Area::factory()->level('district')->create(['name_en' => 'Barguna', 'name_bn' => 'বরগুনা']);
        SettingsFixtures::adminLogin(['ADM']);
        $base = '/admin/settings/low_data.default_on';
        $inBarguna = SettingScope::lookup(area: $district->id);

        $this->withHeaders(SettingsFixtures::inertia())->put($base, [
            'value' => true, 'scope' => 'area', 'scopeId' => $district->id, 'effectiveFrom' => null,
            'expectedVersion' => 0, 'reason' => 'Slow network in Barguna',
        ])->assertStatus(303)->assertRedirect(url($base));

        $overrides = $this->withHeaders(SettingsFixtures::inertia())->get($base)->assertOk()->json('props.overrides');
        expect(app(SettingsService::class)->bool('low_data.default_on', $inBarguna))->toBeTrue()
            ->and(app(SettingsService::class)->bool('low_data.default_on'))->toBeFalse()
            ->and($overrides)->toHaveCount(1)
            ->and($overrides[0])->toMatchArray(['scope' => 'area', 'scopeId' => $district->id, 'value' => true, 'isCleared' => false])
            ->and($overrides[0]['clearUrl'])->toEndWith("{$base}/overrides/area/{$district->id}");

        $this->withHeaders(SettingsFixtures::inertia())->delete("{$base}/overrides/area/{$district->id}", [
            'expectedVersion' => $overrides[0]['expectedVersion'], 'reason' => 'The network is fixed',
        ])->assertStatus(303)->assertRedirect(url($base));

        expect(app(SettingsService::class)->bool('low_data.default_on', $inBarguna))->toBeFalse()
            ->and(DB::table('setting_changes')->where('key', 'low_data.default_on')->pluck('action')->sort()->values()->all())
            ->toBe(['clear', 'set']);
    });

    it('journey 8: ADM saves a brand colour and the support phone; the next page load and the app config use them, and the history shows the save', function (): void {
        SettingsFixtures::adminLogin(['ADM'], stepUp: true);
        $primary = '#0B6E66';

        $this->withHeaders(SettingsFixtures::inertia())->put('/admin/brand', [
            'nameEn' => 'Dorodi', 'nameBn' => 'দরদী', 'colourTokens' => ['primary' => $primary] + BrandTokens::DESIGN,
            'supportPhone' => '09611-000099', 'logoFileId' => null, 'brandVersion' => 0, 'reason' => 'New brand colour',
        ])->assertStatus(303);

        $next = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/brand')->assertOk();
        $history = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/brand/history')->assertOk()->json('props.history.data');

        expect($next->json('props.brand.css_vars')['--dorodi-primary-600'] ?? null)->toBe($primary)
            ->and($next->json('props.values.supportPhone'))->toBe('09611-000099')
            ->and($this->getJson('/api/v1/meta/app-config')->assertOk()->json('brand.support_phone'))->toBe('09611-000099')
            ->and($history)->toHaveCount(2)
            ->and(collect($history)->pluck('reason')->unique()->all())->toBe(['New brand colour']);
    });

    it('journey 14: a scheduled post is not on /api/v1/cms/posts before its minute and is from it', function (): void {
        SettingsFixtures::adminLogin(['CE']);
        $entry = CmsFixtures::entry('post', 'dengue-signs');
        $version = CmsFixtures::newest($entry);
        $slugs = fn (): array => collect($this->getJson('/api/v1/cms/posts?locale=en')->assertOk()->json('data'))->pluck('slug')->all();

        // 22 January 2027, 08:00 in Dhaka = 02:00 UTC; the clock starts at 15 January 06:00 UTC.
        $this->post("/admin/cms/entries/{$entry->id}/publish", ['versionId' => $version->id, 'scheduledFor' => '2027-01-22 08:00'])
            ->assertStatus(303);

        $this->clock->set('2027-01-22 01:59:59');
        expect($slugs())->not->toContain('dengue-signs');
        $this->getJson('/api/v1/cms/posts/dengue-signs?locale=en')->assertNotFound();

        $this->clock->set('2027-01-22 02:00:00');
        expect($slugs())->toContain('dengue-signs');
        $this->getJson('/api/v1/cms/posts/dengue-signs?locale=en')->assertOk()->assertJsonPath('live_at', '2027-01-22T02:00:00Z');
    });
});

describe('roles and staff (journeys 10, 11, 12, 18)', function (): void {
    beforeEach(function (): void {
        $this->clock = AccessFixtures::boot();
        $this->admin = AccessFixtures::actor(['ADM']);
    });

    it('journey 10: the invite route never gives the admin role, whatever the form sends', function (): void {
        $this->postJson('/admin/staff', [
            'phone' => '01712345678', 'phoneAgain' => '01712345678', 'displayName' => 'Farzana Akter', 'title' => null,
            'email' => null, 'roles' => ['ADM'], 'reason' => 'New night shift lead',
        ])->assertStatus(422)->assertJsonPath('code', 'role_needs_enrolment');

        expect(DB::table('staff_profiles')->where('display_name', 'Farzana Akter')->count())->toBe(0);
    });

    it('journey 11: the role route refuses a health key outside the ceiling and writes nothing', function (): void {
        $role = AccessFixtures::role('OPS');

        $this->putJson("/admin/roles/{$role->id}/permissions", [
            'add' => ['vault.records.read'], 'remove' => [], 'version' => AccessFixtures::version($role), 'reason' => 'Try it',
        ])->assertStatus(422)->assertJsonPath('code', 'outside_role_ceiling');

        expect(AccessFixtures::keys('OPS'))->not->toContain('vault.records.read');
    });

    it('journey 12: the role route never changes the admin role', function (): void {
        $role = AccessFixtures::role('ADM');
        $before = AccessFixtures::keys('ADM');

        $this->putJson("/admin/roles/{$role->id}/permissions", [
            'add' => [], 'remove' => ['foundation.roles.manage'], 'version' => AccessFixtures::version($role), 'reason' => 'Try it',
        ])->assertStatus(422)->assertJsonPath('code', 'role_not_editable');

        expect(AccessFixtures::keys('ADM'))->toBe($before);
    });

    it('journey 18: a stale role save from the page goes back to the role page, which then has the fresh ticks, the fresh version and the words', function (): void {
        $role = AccessFixtures::role('OPS');
        $url = "/admin/roles/{$role->id}/permissions";
        $page = url("/admin/roles/{$role->id}");
        $opened = AccessFixtures::version($role);

        // The first admin saves.
        $this->putJson($url, ['add' => ['foundation.backups.read_status'], 'remove' => [], 'version' => $opened, 'reason' => 'First'])
            ->assertStatus(303);

        // The second save comes from the page opened before it.
        $this->withHeaders(SettingsFixtures::inertia($page))
            ->put($url, ['add' => [], 'remove' => ['accounts.dependants.manage'], 'version' => $opened, 'reason' => 'Second'])
            ->assertStatus(409)->assertHeader('X-Inertia-Redirect', $page);

        $props = $this->withHeaders(SettingsFixtures::inertia())->get($page)->assertOk()->json('props');
        $granted = collect($props['permissions'])->filter(fn (array $row): bool => $row['granted'])->pluck('key');

        expect($props['errors'][StaleWrite::CODE] ?? null)->toBe(__(StaleWrite::WORDS))
            ->and($props['version'])->toBe(AccessFixtures::version($role))
            ->and($props['version'])->not->toBe($opened)
            ->and($granted->all())->toContain('foundation.backups.read_status', 'accounts.dependants.manage')
            ->and(AccessFixtures::keys('OPS'))->toContain('accounts.dependants.manage');
    });
});
