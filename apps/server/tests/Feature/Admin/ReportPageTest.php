<?php

declare(strict_types=1);

use App\Core\Reports\Column;
use App\Core\Reports\Reports;
use App\Core\Reports\Sight;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\ReportFixtures as R;
use Tests\Support\SupportFixtures;

/* The page of a report (AD-53; plan-WP-24 decisions 6 to 10): each role gets its own reports, for days that can be asked, and the first rows. */

const WP24A_REPORTS = ['consults', 'money', 'refunds', 'payouts', 'doctors', 'doctors_work', 'complaints'];

beforeEach(function (): void {
    $this->withoutVite();
    TestClock::install('2027-01-20 06:00:00');
    AccessFixtures::boot('2027-01-20 06:00:00');
});

it('opens the reports of a role and hides the others, as if they were not there', function (string $role, array $theirs): void {
    $staff = AccessFixtures::staff([$role]);

    foreach (WP24A_REPORTS as $key) {
        SupportFixtures::get($staff, "/admin/reports/{$key}")->assertStatus(in_array($key, $theirs, true) ? 200 : 404);
    }
    $page = SupportFixtures::page($staff, "/admin/reports/{$theirs[0]}");
    expect(array_column($page['reports'], 'key'))->toEqualCanonicalizing($theirs);
    SupportFixtures::get($staff, '/admin/reports')->assertRedirect($page['reports'][0]['url']);
})->with([
    ['OPS', ['consults', 'complaints']],
    ['FIN', ['money', 'refunds', 'payouts', 'doctors']],
    ['ADM', ['consults', 'money', 'refunds', 'payouts', 'doctors', 'complaints']],
    ['ML', ['consults', 'doctors_work', 'complaints']],
    ['APR', ['consults', 'money', 'doctors', 'complaints']],
]);

it('is closed to whoever may run no reports, and to whoever is not signed in', function (): void {
    SupportFixtures::get(AccessFixtures::staff(['CE']), '/admin/reports/consults')->assertForbidden();
    auth()->guard()->logout();
    test()->flushSession()->get('/admin/reports/consults')->assertRedirect();
});

it('begins with this month so far, and for sums with the last month that is over', function (): void {
    expect(SupportFixtures::page(AccessFixtures::staff(['OPS']), '/admin/reports/consults'))->toMatchArray(['from' => '2027-01-01', 'to' => '2027-01-20', 'onlyMonths' => false, 'minCell' => null, 'asOf' => '2027-01-20T06:00:00Z'])
        ->and(SupportFixtures::page(AccessFixtures::staff(['APR']), '/admin/reports/consults'))->toMatchArray(['from' => '2026-12-01', 'to' => '2026-12-31', 'onlyMonths' => true, 'minCell' => 5, 'orderUrl' => '/admin/exports']);
});

it('sends days nobody can have back to the page with words', function (string $role, array $asked, string $word): void {
    SupportFixtures::in(AccessFixtures::staff([$role]));
    $answer = OfficeFixtures::visit('/admin/reports/consults?'.http_build_query($asked));
    $words = json_decode((string) file_get_contents(lang_path('json/reports/en.json')), true)["reports.wrong.{$word}"];

    $answer->assertRedirect('/admin/reports/consults')->assertSessionHasErrors(['from' => str_replace('{days}', '366', $words)]);
})->with([
    'no such day' => ['OPS', ['from' => '2027-02-30', 'to' => '2027-03-01'], 'days'],
    'the end before the beginning' => ['OPS', ['from' => '2027-01-02', 'to' => '2027-01-01'], 'days'],
    'one day alone' => ['OPS', ['from' => '2027-01-02'], 'days'],
    'a list of days' => ['OPS', ['from' => ['2027-01-02'], 'to' => '2027-01-03'], 'days'],
    'more than a year' => ['OPS', ['from' => '2026-01-01', 'to' => '2027-01-02'], 'too_long'],
    'half a month of sums' => ['APR', ['from' => '2026-12-01', 'to' => '2026-12-15'], 'months'],
    'a month of sums that still runs' => ['APR', ['from' => '2027-01-01', 'to' => '2027-01-31'], 'months'],
    'a choice that is none' => ['OPS', ['from' => '2027-01-01', 'to' => '2027-01-02', 'only' => ['mode' => 'letter']], 'choice'],
]);

it('takes no choice that the sums would give people away with', function (): void {
    $page = SupportFixtures::page(AccessFixtures::staff(['ML']), '/admin/reports/consults?from=2026-12-01&to=2026-12-31&only[mode]=video');

    expect(array_column($page['choices'], 'part'))->toBe(['field'])->and($page['choices'][0]['value'])->toBeNull();
});

it('shows the first fifty rows and the sums of all', function (): void {
    R::done(52, '2027-01-19T05:00:00Z');
    $page = SupportFixtures::page(AccessFixtures::staff(['OPS']), '/admin/reports/consults?from=2027-01-19&to=2027-01-19');

    expect($page['rows'])->toHaveCount(50)->and($page['hasMore'])->toBeTrue()->and($page['sums']['done'])->toBe(52)
        ->and(array_column($page['columns'], 'key'))->toBe(array_keys($page['rows'][0]));
});

it('has the words of every report and column in both languages', function (): void {
    foreach (['en', 'bn'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path("json/reports/{$locale}.json")), true);
        foreach (WP24A_REPORTS as $key) {
            $report = app(Reports::class)->get($key);
            $needed = ["reports.{$key}.name", "reports.{$key}.about"];
            foreach (Sight::cases() as $sight) {
                array_push($needed, ...array_map(static fn (Column $one): string => "reports.column.{$one->key}", $report?->columns($sight) ?? []));
            }
            expect(array_diff($needed, array_keys($words)))->toBe([]);
        }
    }
});

it('holds for somebody whose right was taken away a moment ago', function (): void {
    $staff = AccessFixtures::staff(['OPS']);
    SupportFixtures::get($staff, '/admin/reports/consults')->assertOk();
    DB::table('role_permissions')->whereNotIn('role_id', DB::table('roles')->select('id')->where('code', 'ADM'))->whereIn('permission_id', DB::table('permissions')->select('id')->where('key', 'admin.reports.run'))->delete();
    Cache::flush();
    app()->forgetScopedInstances();

    SupportFixtures::get($staff, '/admin/reports/consults')->assertForbidden();
});

it('follows the setting of the longest time', function (): void {
    app(SettingsService::class)->asSystem()->set('reports.max_days', 31, SettingScope::global(), 'Test');
    SupportFixtures::in(AccessFixtures::staff(['OPS']));

    OfficeFixtures::visit('/admin/reports/consults?from=2027-01-01&to=2027-02-01')->assertSessionHasErrors('from');
});
