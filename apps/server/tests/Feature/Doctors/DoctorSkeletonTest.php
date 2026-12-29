<?php

declare(strict_types=1);

use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use Tests\Support\DoctorsPagesContract;

/*
 * What the groups of round 2 find in place (plan-WP-11, order of work 1K; piece 1K-b): a contract every page type of which
 * can be read, one route file and one folder of words for each group, and tabs that mean the same on both sides.
 */

it('has a readable page type behind every component of the contract', function (): void {
    $components = DoctorsPagesContract::components();

    expect($components)->toHaveCount(17);
    foreach (array_keys($components) as $component) {
        // An empty page misses its keys: the type was found and has some.
        expect(DoctorsPagesContract::mismatches($component, []))->not->toBe([], $component);
    }
});

it('finds a key too many and a key too few, also deep inside', function (): void {
    $row = ['id' => 's', 'startsAt' => 'x', 'endsAt' => 'x', 'rosterUrl' => null];

    expect(DoctorsPagesContract::typeMismatches('SupervisedShiftNotice', $row))->toBe([])
        ->and(DoctorsPagesContract::typeMismatches('SupervisedShiftNotice', [...$row, 'phone' => 'x']))->toBe(['SupervisedShiftNotice: extra phone'])
        ->and(DoctorsPagesContract::typeMismatches('SupervisedShiftNotice', array_diff_key($row, ['id' => 1])))->toBe(['SupervisedShiftNotice: missing id'])
        ->and(DoctorsPagesContract::declares('admin/doctors/show', 'account'))->toBeTrue()
        ->and(DoctorsPagesContract::declares('admin/doctors/show', 'nid'))->toBeFalse();
});

it('names the tabs of a doctor the same way in the Policy, in the contract and in the words', function (): void {
    preg_match('/export type DoctorTabKey =(.*?);/s', (string) file_get_contents(resource_path('js/types/doctors-pages.d.ts')), $type);
    preg_match_all("/'([a-z]+)'/", $type[1] ?? '', $keys);
    $words = json_decode((string) file_get_contents(lang_path('json/doctors_common/en.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($keys[1])->toEqualCanonicalizing(array_keys(DoctorAdminPolicy::TABS));
    foreach ($keys[1] as $key) {
        expect($words)->toHaveKey("doctors_common.tab.{$key}")
            ->and(is_file(resource_path("js/pages/admin/doctors/tabs/{$key}.tsx")))->toBeTrue($key);
    }
});

it('loads one route file for each group and leaves none out', function (): void {
    $files = array_map(basename(...), glob(app_path('Modules/Doctors/routes/*.php')) ?: []);
    $provider = (string) file_get_contents(app_path('Modules/Doctors/DoctorsServiceProvider.php'));

    expect($files)->toEqualCanonicalizing([
        'web-apply.php', 'web-review.php', 'web-catalogue.php', 'web-schedule.php', 'web-roster.php', 'web-roster-swaps.php',
        'api-public.php', 'api-doctor.php', 'media.php',
    ]);
    foreach ($files as $file) {
        expect($provider)->toContain($file);
    }
});

it('has a folder of words for each group, in both languages', function (string $namespace): void {
    foreach (['bn', 'en'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path("json/{$namespace}/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
        expect($words)->not->toBe([]);
    }
})->with(['doctors', 'doctors_admin', 'fees', 'schedule', 'roster', 'roster_swaps', 'doctors_common']);
