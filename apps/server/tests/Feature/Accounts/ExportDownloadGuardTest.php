<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decisions 30, 46 and 49 (group D1): the right form of two cases of ExportDownloadTest. There the step-up case
 * makes six calls where the exports limiter gives five a day, and the removed-dependant case writes a setting after a
 * web request, which SettingsService refuses. Same rules, asked in an order that can happen.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

it('asks for a fresh step-up, on the website and in the app, and counts nothing', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    $web = "/app/data-requests/{$request->id}/download";

    PeopleFixtures::web($user);
    PeopleFixtures::visit($web)->assertRedirect('/app/account/data-rights')->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    test()->getJson($web)->assertForbidden()->assertJsonPath('code', 'step_up_required');
    PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], PeopleFixtures::app($user))->assertForbidden()->assertJsonPath('code', 'step_up_required');

    expect((int) DB::table('export_jobs')->where('id', $job->id)->value('download_count'))->toBe(0)
        ->and(DB::table('access_logs')->where('subject_id', $request->id)->count())->toBe(0)
        ->and(AccessFixtures::audits('export.downloaded'))->toHaveCount(0);
});

it('waits out the cool-off after a PIN reset, on the website and in the app, and counts nothing', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    $web = "/app/data-requests/{$request->id}/download";
    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit($web)->assertRedirect('/app/account/data-rights')->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');
    PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], PeopleFixtures::app($user, stepUp: true))->assertStatus(409)->assertJsonPath('code', 'cooloff_active');

    expect((int) DB::table('export_jobs')->where('id', $job->id)->value('download_count'))->toBe(0)
        ->and(AccessFixtures::audits('export.downloaded'))->toHaveCount(0);
});

it('lets the manager download a removed dependant\'s export inside the restore window, and not after it', function (): void {
    app(SettingsService::class)->asSystem()->set('data_rights.export_link_hours', 168, SettingScope::global(), 'Test');
    [$user, , $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($user, $group, $child);
    [$request, $job] = RightsFixtures::export($user, $child);
    $web = "/app/data-requests/{$request->id}/download";
    $api = "/api/v1/me/data-requests/{$request->id}/download";

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit($web)->assertOk();
    PeopleFixtures::api('get', $api, [], PeopleFixtures::app($user, stepUp: true))->assertOk();

    // Past the restore window (30 days) nothing of the removed dependant answers, whatever the export's own hour says.
    DB::table('export_jobs')->where('id', $job->id)->update(['expires_at' => $this->clock->now()->addDays(40)->format('Y-m-d H:i:s.uP')]);
    $this->clock->advance('31 days');
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit($web)->assertNotFound();
    PeopleFixtures::api('get', $api, [], PeopleFixtures::app($user, stepUp: true))->assertNotFound();

    expect((int) DB::table('export_jobs')->where('id', $job->id)->value('download_count'))->toBe(2);
});
