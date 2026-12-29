<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Admin\Actions\CreateCmsEntry;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FactorsFixtures;
use Tests\Support\ReviewPages;

/*
 * sample:reset after a sample login wrote through a WP-09 screen (found by the step 6 round trip: CE published a page,
 * then sample:reset stopped on cms_entry_versions_edited_by_foreign with a raw database error and removed nothing).
 * R8 keeps the author of a published rule set; the same rule holds for the rows a WP-09 screen writes that a reset
 * never removes: a CMS version (edited_by; the sample's own entries are written by the system actor), a setting change
 * (append-only, changed_by) and its level (settings.updated_by), and a rule set contribution (the list only grows).
 * The login is kept, locked and without roles, the reset finishes, and the next seed opens it again. The runner is
 * called as sample:reset calls it after the typed RESET (SampleCommandsTest holds the command's own words).
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    Artisan::call('db:seed', ['--class' => DatabaseSeeder::class]);
    app(SampleRunner::class)->run(SampleAction::Seed);
    // set() checks the edit permission and the step-up itself (WP-07 group B); this test is about the reset.
    FactorsFixtures::allowSettings();
});

// A sample seed stores a real picture for every document.
afterEach(fn () => ReviewPages::sweep());

function sampleResetLogin(string $code): User
{
    return User::query()->where('email', strtolower($code).'@sample.dorodi.invalid')->sole();
}

dataset('rows a WP-09 screen writes as a sample login', [
    'CE writes a CMS page (cms_entry_versions.edited_by)' => ['CE', function (User $author): void {
        app(CreateCmsEntry::class)->handle('page', 'reset-keeps-author', 'রিসেট', 'Reset keeps the author', $author->id);
    }],
    'ML changes a setting (setting_changes.changed_by, settings.updated_by)' => ['ML', function (User $author): void {
        Auth::guard('web')->setUser($author);
        app(SettingsService::class)->set('booking.max_days_ahead', 29, SettingScope::global(), 'reset keeps the author');
    }],
    'ML adds to a draft ADM started (rule_set_contributors.user_id)' => ['ML', function (User $author): void {
        $draft = (string) DB::table('rule_sets')->insertGetId([
            'kind' => 'helplines', 'version_no' => (int) DB::table('rule_sets')->where('kind', 'helplines')->max('version_no') + 1,
            'status' => 'draft', 'title' => 'Reset keeps the author', 'change_note' => 'a draft started in the editor',
            'created_by' => sampleResetLogin('ADM')->id, 'sample_mode' => true,
        ]);
        DB::table('rule_set_contributors')->insert(['rule_set_id' => $draft, 'user_id' => $author->id, 'first_action' => 'entry_added']);
    }],
]);

it('keeps a sample login whose row outlives the reset (locked, no roles), finishes, and the next seed opens it again', function (string $code, Closure $write): void {
    $author = sampleResetLogin($code);
    $write($author);
    Auth::guard('web')->forgetUser();

    $reset = app(SampleRunner::class)->run(SampleAction::Reset);

    expect($reset->status)->toBe(SampleRunStatus::Ok)
        ->and(User::query()->whereKey($author->id)->value('status'))->toBe('locked')
        ->and(DB::table('user_roles')->where('user_id', $author->id)->whereNull('revoked_at')->count())->toBe(0);

    // BookingSample books as the logins do, so what counts is what their roles really allow.
    app()->forgetInstance(PermissionLookup::class);
    app(SampleRunner::class)->run(SampleAction::Seed);
    expect(User::query()->whereKey($author->id)->value('status'))->toBe('active');
})->with('rows a WP-09 screen writes as a sample login');
