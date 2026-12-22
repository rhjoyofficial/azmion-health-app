<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Jobs\PruneExportsJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 30 (group D1): the download of a ready export and the hourly tidy-up.
 * The download is the second guarded step (the ask was the first): the person, a family manager or the manager of a
 * dependant removed inside the restore window, with a fresh step-up and outside the PIN-reset cool-off; it is counted
 * by one conditional UPDATE, written to the access log and the audit log, and the file comes in the answer of that same
 * request: no link to it exists. Runs against the real Garage S3 store, test buckets only.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

function xdlWeb(DataRightsRequest $request): string
{
    return "/app/data-requests/{$request->id}/download";
}

function xdlApi(DataRightsRequest $request): string
{
    return "/api/v1/me/data-requests/{$request->id}/download";
}

function xdlCount(ExportJob $job): int
{
    return (int) DB::table('export_jobs')->where('id', $job->id)->value('download_count');
}

it('gives the file to the person on the website: counted, in the access log and the audit log, never cached', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    [$request, $job] = RightsFixtures::export($user, $person);

    PeopleFixtures::web($user, stepUp: true);
    $answer = PeopleFixtures::visit(xdlWeb($request))->assertOk();

    $answer->assertHeader('Content-Type', 'application/zip')->assertHeader('X-Content-Type-Options', 'nosniff');
    $zip = RightsFixtures::unzip($answer->streamedContent());
    $log = DB::table('access_logs')->where('person_id', $person->id)->where('subject_type', 'data_rights_requests')->get();
    expect((string) $answer->headers->get('Content-Disposition'))->toStartWith('attachment;')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(array_keys($zip))->toContain('data.json', 'summary.html', 'README.txt')
        ->and($zip['data.json'])->toContain('Rahima Begum')
        ->and(xdlCount($job))->toBe(1)
        ->and($log)->toHaveCount(1)
        ->and($log[0]->subject_id)->toBe($request->id)
        ->and($log[0]->user_id)->toBe($user->id)
        ->and($log[0]->basis)->toBe('own')
        ->and(AccessFixtures::audits('export.downloaded'))->toHaveCount(1)
        ->and(RightsFixtures::auditText('export.downloaded'))->not->toContain('Rahima');
});

it('gives the file to the app the same way', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    [$request, $job] = RightsFixtures::export($user, $person);

    $answer = PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($user, stepUp: true))->assertOk();

    expect(array_keys(RightsFixtures::unzip($answer->streamedContent())))->toContain('data.json')
        ->and($answer->headers->get('Content-Type'))->toBe('application/zip')
        ->and(xdlCount($job))->toBe(1)
        ->and(DB::table('access_logs')->where('person_id', $person->id)->where('subject_id', $request->id)->count())->toBe(1)
        ->and(AccessFixtures::audits('export.downloaded'))->toHaveCount(1);
});

it('asks for a fresh step-up and waits out the cool-off, on the website and in the app, and counts nothing', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);

    PeopleFixtures::web($user);
    PeopleFixtures::visit(xdlWeb($request))->assertRedirect('/app/account/data-rights')->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    test()->getJson(xdlWeb($request))->assertForbidden()->assertJsonPath('code', 'step_up_required');
    PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($user))->assertForbidden()->assertJsonPath('code', 'step_up_required');

    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit(xdlWeb($request))->assertRedirect('/app/account/data-rights')->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');
    PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($user, stepUp: true))->assertStatus(409)->assertJsonPath('code', 'cooloff_active');

    expect(xdlCount($job))->toBe(0)
        ->and(DB::table('access_logs')->where('subject_id', $request->id)->count())->toBe(0)
        ->and(AccessFixtures::audits('export.downloaded'))->toHaveCount(0);
});

it('counts the downloads: after data_rights.export_max_downloads the file is gone for good', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    app(SettingsService::class)->asSystem()->set('data_rights.export_max_downloads', 2, SettingScope::global(), 'Test');
    [$request, $job] = RightsFixtures::export($user, $person);
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::visit(xdlWeb($request))->assertOk();
    [, $props] = PeopleFixtures::page('/app/account/data-rights');
    $left = $props['requests']['data'][0]['export']['downloadsLeft'];
    $url = $props['requests']['data'][0]['downloadUrl'];
    PeopleFixtures::visit(xdlWeb($request))->assertOk();
    test()->getJson(xdlWeb($request))->assertStatus(410)->assertJsonPath('code', 'export_gone');
    PeopleFixtures::visit(xdlWeb($request))->assertRedirect('/app/account/data-rights')->assertSessionHasErrors('form');
    [, $after] = PeopleFixtures::page('/app/account/data-rights');

    expect($left)->toBe(1)
        ->and($url)->toBe(xdlWeb($request))
        ->and($after['requests']['data'][0]['export']['downloadsLeft'])->toBe(0)
        ->and($after['requests']['data'][0]['downloadUrl'])->toBeNull()
        ->and(xdlCount($job))->toBe(2)
        ->and(AccessFixtures::audits('export.downloaded'))->toHaveCount(2);
});

it('refuses a file past its hour before the hourly job has said so, and counts nothing', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    $this->clock->advance('24 hours');

    PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($user, stepUp: true))->assertStatus(410)->assertJsonPath('code', 'export_gone');

    expect(xdlCount($job))->toBe(0)->and($job->refresh()->status)->toBe('ready');
});

it('says the file is not ready while it is being made, and that it is gone once the export failed', function (): void {
    Queue::fake([ExportDataJob::class]);
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    $headers = PeopleFixtures::app($user, stepUp: true);

    PeopleFixtures::api('get', xdlApi($request), [], $headers)->assertStatus(409)->assertJsonPath('code', 'export_not_ready');
    (new ExportDataJob($job->id))->failed(new RuntimeException('no store'));
    PeopleFixtures::api('get', xdlApi($request), [], $headers)->assertStatus(410)->assertJsonPath('code', 'export_gone');

    expect(xdlCount($job))->toBe(0);
});

it('answers 404 for a request that is not an export', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction']);

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit(xdlWeb($request))->assertNotFound();
    PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($user, stepUp: true))->assertNotFound();
    PeopleFixtures::api('get', '/api/v1/me/data-requests/not-an-id/download', [], PeopleFixtures::app($user, stepUp: true))->assertNotFound();
});

it('lets a family manager download a dependant\'s export, as acting for them', function (): void {
    [$user, , , $child] = RightsFixtures::family();
    [$request, $job] = RightsFixtures::export($user, $child);

    PeopleFixtures::web($user, stepUp: true);
    $answer = PeopleFixtures::visit(xdlWeb($request))->assertOk();

    expect(RightsFixtures::unzip($answer->streamedContent())['data.json'])->toContain($child->id)
        ->and(xdlCount($job))->toBe(1)
        ->and(DB::table('access_logs')->where('person_id', $child->id)->where('subject_id', $request->id)->value('basis'))->toBe('acting_for');
    ActingFor::assertAuditedActingFor($child->id, 'export.downloaded');
});

it('answers 404 to a caregiver, a stranger and an adult who does not manage, on the website and in the app', function (string $who): void {
    [$manager, , $group, $child] = RightsFixtures::family();
    [$request, $job] = RightsFixtures::export($manager, $child);
    $asker = match ($who) {
        'caregiver' => RightsFixtures::caregiver($child),
        'stranger' => PeopleFixtures::patient('Stranger One')[0],
        'adult' => (function () use ($group): User {
            [$adult, $own] = PeopleFixtures::patient('Salma Khatun');
            PeopleFixtures::adult($group, $own, manages: false);

            return $adult;
        })(),
    };

    PeopleFixtures::web($asker, stepUp: true);
    PeopleFixtures::visit(xdlWeb($request))->assertNotFound();
    PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($asker, stepUp: true))->assertNotFound();

    expect(xdlCount($job))->toBe(0)
        ->and(DB::table('access_logs')->where('subject_id', $request->id)->count())->toBe(0);
})->with(['caregiver', 'stranger', 'adult']);

it('lets the manager download a removed dependant\'s export inside the restore window, and not after it', function (): void {
    [$user, , $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($user, $group, $child);
    app(SettingsService::class)->asSystem()->set('data_rights.export_link_hours', 168, SettingScope::global(), 'Test');
    [$request, $job] = RightsFixtures::export($user, $child);

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit(xdlWeb($request))->assertOk();
    PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($user, stepUp: true))->assertOk();

    // Past the restore window (30 days) nothing of the removed dependant answers, whatever the export's own hour says.
    DB::table('export_jobs')->where('id', $job->id)->update(['expires_at' => $this->clock->now()->addDays(40)->format('Y-m-d H:i:s.uP')]);
    $this->clock->advance('31 days');
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit(xdlWeb($request))->assertNotFound();
    PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($user, stepUp: true))->assertNotFound();

    expect(xdlCount($job))->toBe(2);
});

it('refuses the wrong account kind and a guest', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    app('auth')->forgetGuards();
    test()->flushSession();

    test()->getJson(xdlWeb($request))->assertUnauthorized();
    PeopleFixtures::api('get', xdlApi($request))->assertUnauthorized();
    AccessFixtures::actor(['OPS'], stepUp: true);
    test()->getJson(xdlWeb($request))->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    $doctor = FlowsFixtures::login(['DOC']);
    PeopleFixtures::api('get', xdlApi($request), [], ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($doctor, ['app:doctor'])])->assertForbidden();

    expect(xdlCount($job))->toBe(0);
});

it('stays open to a person whose required consent is not current', function (): void {
    $user = FlowsFixtures::patient(consent: false);
    $person = Person::query()->where('user_id', $user->id)->sole();
    $user->forceFill(['consent_check_due' => true])->save();
    [$request, $job] = RightsFixtures::export($user, $person);

    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::visit('/app/account')->assertRedirect('/app/consent/renew');
    PeopleFixtures::visit(xdlWeb($request))->assertOk();
    PeopleFixtures::api('get', '/api/v1/me', [], PeopleFixtures::app($user, stepUp: true))->assertForbidden()->assertJsonPath('code', 'consent_required');
    PeopleFixtures::api('get', xdlApi($request), [], PeopleFixtures::app($user, stepUp: true))->assertOk();

    expect(xdlCount($job))->toBe(2);
});

it('counts every download on the exports limiter', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    app(SettingsService::class)->asSystem()->set('data_rights.export_max_downloads', 10, SettingScope::global(), 'Test');
    [$request, $job] = RightsFixtures::export($user, $person);
    PeopleFixtures::web($user, stepUp: true);

    // The ask was the first of the 5 a day.
    foreach (range(1, 4) as $ignored) {
        PeopleFixtures::visit(xdlWeb($request))->assertOk();
    }
    test()->getJson(xdlWeb($request))->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');

    expect(xdlCount($job))->toBe(4);
});

/* The hourly tidy-up. */

/** Runs PruneExportsJob once and gives it back, with what it did. */
function xdlPrune(): PruneExportsJob
{
    $job = new PruneExportsJob;
    app()->call([$job, 'handle']);

    return $job;
}

it('marks a ready export past its hour expired, and keeps the file until retention.exports.days', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $job] = RightsFixtures::export($user, $person);

    $this->clock->advance('23 hours');
    $early = xdlPrune();
    $status = $job->refresh()->status;
    $this->clock->advance('1 hour');
    $run = xdlPrune();

    expect($early->expired)->toBe(0)
        ->and($status)->toBe('ready')
        ->and($run->expired)->toBe(1)
        ->and($run->deleted)->toBe(0)
        ->and($job->refresh()->status)->toBe('expired')
        ->and(StoredFile::query()->findOrFail($job->file_id)->isDeleted())->toBeFalse()
        ->and(RightsFixtures::rawObject((string) $job->file_id))->not->toBeNull()
        ->and(DB::table('deletion_logs')->count())->toBe(0);
});

it('deletes the file of an export older than retention.exports.days, with one deletion log row, once', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $job] = RightsFixtures::export($user, $person);
    [, $other] = PeopleFixtures::patient('Young Export');
    $this->clock->advance('6 days');
    [, $young] = RightsFixtures::export(User::query()->findOrFail($other->user_id), $other);
    $this->clock->advance('1 day');

    $run = xdlPrune();
    $again = xdlPrune();

    $log = DB::table('deletion_logs')->get();
    expect($run->deleted)->toBe(1)
        ->and($again->deleted)->toBe(0)
        ->and(StoredFile::query()->findOrFail($job->file_id)->isDeleted())->toBeTrue()
        ->and(RightsFixtures::rawObject((string) $job->file_id))->toBeNull()
        ->and($job->refresh()->status)->toBe('expired')
        ->and(StoredFile::query()->findOrFail($young->file_id)->isDeleted())->toBeFalse()
        ->and($log)->toHaveCount(1)
        ->and($log[0]->data_type)->toBe('export_jobs')
        ->and($log[0]->record_id)->toBe($job->id)
        ->and($log[0]->person_id)->toBe($person->id)
        ->and($log[0]->method)->toBe('deleted')
        ->and($log[0]->trigger)->toBe('retention')
        ->and($log[0]->rule_key)->toBe('retention.exports.days')
        ->and($log[0]->rule_value)->toBe('7')
        ->and($log[0]->files_deleted)->toBe(1)
        ->and(Str::isUuid($log[0]->job_run_id))->toBeTrue()
        ->and(CarbonImmutable::parse($log[0]->deleted_at)->equalTo($this->clock->now()))->toBeTrue();
});

it('reads the days from the setting', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    app(SettingsService::class)->asSystem()->set('retention.exports.days', 2, SettingScope::global(), 'Test');
    [, $job] = RightsFixtures::export($user, $person);
    $this->clock->advance('2 days');

    xdlPrune();

    expect(StoredFile::query()->findOrFail($job->file_id)->isDeleted())->toBeTrue()
        ->and(DB::table('deletion_logs')->value('rule_value'))->toBe('2');
});

it('keeps the file while a legal hold is live for the person, says so, and deletes it after the release', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $job] = RightsFixtures::export($user, $person);
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $hold = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $admin->id]);
    $this->clock->advance('8 days');

    $held = xdlPrune();
    $kept = StoredFile::query()->findOrFail($job->file_id)->isDeleted();
    DB::table('legal_holds')->where('id', $hold->id)->update(['released_at' => $this->clock->now()->format('Y-m-d H:i:s.uP'), 'released_by' => $admin->id, 'release_reason' => 'The case is closed by the court order 12.']);
    $free = xdlPrune();

    expect($held->kept)->toBe(1)
        ->and($held->deleted)->toBe(0)
        ->and($held->expired)->toBe(1)
        ->and($kept)->toBeFalse()
        ->and($free->kept)->toBe(0)
        ->and($free->deleted)->toBe(1)
        ->and(StoredFile::query()->findOrFail($job->file_id)->isDeleted())->toBeTrue()
        ->and(DB::table('deletion_logs')->count())->toBe(1);
});

it('runs every hour, never two at a time', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn (object $event): bool => $event->description === PruneExportsJob::class);

    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 * * * *')->and($event->withoutOverlapping)->toBeTrue();
});
