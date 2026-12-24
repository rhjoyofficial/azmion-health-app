<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Jobs\PruneExportsJob;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Foundation\Models\ExportJob;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 30 after review RW8D1 (M2, M3 and the guards no test saw): the file of an export is a whole health
 * record, so no way through the job leaves one behind that nobody knows of, none deletes one a page still offers, and the
 * number and devices of a login go to that login alone.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Queue::fake([ExportDataJob::class]);
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** Registers a section that does $work when the export reads it. */
function xfcWhileBuilding(Closure $work): void
{
    app()->instance('xfc.section', new class($work) implements PersonDataSection
    {
        public function __construct(private readonly Closure $work) {}

        public function key(): string
        {
            return 'xfc.section';
        }

        public function tables(): array
        {
            return ['person_allergies'];
        }

        public function export(string $personId, ExportBundle $bundle): void
        {
            ($this->work)();
        }

        public function erase(string $personId, ErasureContext $ctx): ErasureReport
        {
            return new ErasureReport;
        }
    });
    app()->tag(['xfc.section'], PersonDataRegistry::SECTIONS);
}

function xfcRun(ExportJob $job): ?Throwable
{
    app()->forgetScopedInstances();
    try {
        app()->call([new ExportDataJob($job->id), 'handle']);
    } catch (Throwable $problem) {
        return $problem;
    }

    return null;
}

/** What a worker leaves behind that was killed after it stored the file: a live file no export names. */
function xfcOrphan(User $user, Person $person, ExportJob $job): StoredFile
{
    app(ExportJobs::class)->start($job->id);

    return app(FileStore::class)->storeGenerated(ObjectPath::export($job->id), 'whole record', 'application/zip', 'my-data.zip', $person->id, $user->id);
}

function xfcLiveFiles(): int
{
    return StoredFile::query()->whereNull('deleted_at')->count();
}

/* Files nobody would find again. */

it('deletes what an earlier try of the same export left in the store when it tries again', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $job] = RightsFixtures::export($user, $person);
    [$other, $stranger] = PeopleFixtures::patient('Other One');
    [, $otherJob] = RightsFixtures::export($other, $stranger);
    $orphan = xfcOrphan($user, $person, $job);
    $untouched = xfcOrphan($other, $stranger, $otherJob);
    // Until a try has run out of time it may still be at work, and nobody builds the export beside it (plan decision 30).
    $this->clock->advance('6 minutes');

    $problem = xfcRun($job);

    expect($problem)->toBeNull()
        ->and($job->refresh()->status)->toBe('ready')
        ->and($job->file_id)->not->toBe($orphan->id)
        ->and($orphan->refresh()->isDeleted())->toBeTrue()
        ->and(RightsFixtures::rawObject($orphan->id))->toBeNull()
        ->and(StoredFile::query()->findOrFail($job->file_id)->isDeleted())->toBeFalse()
        ->and($untouched->refresh()->isDeleted())->toBeFalse();
});

it('tidies up a file no export names once it is older than the retention, except while a legal hold is live', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $job] = RightsFixtures::export($user, $person);
    $orphan = xfcOrphan($user, $person, $job);
    [$heldUser, $held] = PeopleFixtures::patient('Held One');
    [, $heldJob] = RightsFixtures::export($heldUser, $held);
    $kept = xfcOrphan($heldUser, $held, $heldJob);
    $hold = LegalHold::factory()->create(['person_id' => $held->id, 'placed_by' => AccessFixtures::staff(['ADM'], 'Admin One')->id]);
    $prune = function (): PruneExportsJob {
        $run = new PruneExportsJob;
        app()->call([$run, 'handle']);

        return $run;
    };

    $young = $prune();
    $this->clock->advance('8 days');
    $old = $prune();
    $again = $prune();

    expect([$young->deleted, $young->kept])->toBe([0, 0])
        ->and([$old->deleted, $old->kept])->toBe([1, 1])
        ->and([$again->deleted, $again->kept])->toBe([0, 1])
        ->and($orphan->refresh()->isDeleted())->toBeTrue()
        ->and(RightsFixtures::rawObject($orphan->id))->toBeNull()
        ->and($kept->refresh()->isDeleted())->toBeFalse();
    $log = DB::table('deletion_logs')->get();
    expect($log)->toHaveCount(1)
        ->and($log[0]->data_type)->toBe('files')
        ->and($log[0]->record_id)->toBe($orphan->id)
        ->and($log[0]->person_id)->toBe($person->id)
        ->and($log[0]->rule_key)->toBe('retention.exports.days');

    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => $this->clock->now(), 'release_reason' => 'The case is closed'])->save();
    expect($prune()->deleted)->toBe(1)->and($kept->refresh()->isDeleted())->toBeTrue();
});

it('leaves an export of another kind alone, whatever its age', function (): void {
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $jobId = (string) Str::uuid7();
    $file = app(FileStore::class)->storeGenerated(ObjectPath::export($jobId), 'a report', 'application/zip', 'report.zip', null, $admin->id);
    $report = ExportJob::factory()->create(['id' => $jobId, 'kind' => 'admin_report', 'person_id' => null, 'requested_by' => $admin->id, 'status' => 'ready', 'file_id' => $file->id, 'expires_at' => $this->clock->now()]);
    $this->clock->advance('60 days');

    app()->call([new PruneExportsJob, 'handle']);

    expect($report->refresh()->status)->toBe('ready')
        ->and($file->refresh()->isDeleted())->toBeFalse()
        ->and(app(ExportJobs::class)->find($report->id))->toBeNull()
        ->and(app(ExportJobs::class)->start($report->id))->toBeFalse()
        ->and(app(ExportJobs::class)->takeDownload($report->id, 3))->toBeNull();
});

/* A file a page still offers. */

it('keeps the file of an export that is ready when only the notice after it fails', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    DB::table('notification_templates')->where('key', 'accounts.export_ready')->update(['status' => 'retired']);

    $problem = xfcRun($job);

    expect($problem)->toBeNull()
        ->and($job->refresh()->status)->toBe('ready')
        ->and($request->refresh()->status)->toBe('done')
        ->and(xfcLiveFiles())->toBe(1);
    PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], PeopleFixtures::app($user, stepUp: true))->assertOk();
});

it('never calls an export ready whose file another try has deleted meanwhile', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    StoredFile::created(fn (StoredFile $file) => DB::table('files')->where('id', $file->id)->update(['deleted_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]));

    $problem = xfcRun($job);

    expect($problem)->toBeInstanceOf(RuntimeException::class)
        ->and($job->refresh()->status)->toBe('queued')
        ->and($job->file_id)->toBeNull()
        ->and($request->refresh()->status)->toBe('received');
});

/* What happens while the file is being made. */

it('leaves no live file when the request is cancelled or the person erased during the build', function (string $what): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    xfcWhileBuilding(fn () => $what === 'cancelled'
        ? DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'cancelled'])
        : DB::table('persons')->where('id', $person->id)->update(['erased_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]));

    $problem = xfcRun($job);

    expect($problem)->toBeNull()
        ->and(StoredFile::query()->count())->toBe(1)
        ->and(xfcLiveFiles())->toBe(0)
        ->and($job->refresh()->status)->toBe('expired')
        ->and($job->file_id)->toBeNull()
        ->and(AccessFixtures::notices($user, 'accounts.export_ready'))->toBe(0);
})->with(['cancelled', 'erased']);

it('leaves no live file when the last save fails', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION xfc_refuse() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'xfc: no'; END $$;
        CREATE TRIGGER xfc_refuse BEFORE UPDATE ON export_jobs FOR EACH ROW WHEN (NEW.status = 'ready') EXECUTE FUNCTION xfc_refuse();
        SQL);

    $problem = xfcRun($job);

    expect($problem?->getMessage())->toContain('xfc: no')
        ->and(StoredFile::query()->count())->toBe(1)
        ->and(xfcLiveFiles())->toBe(0)
        ->and($job->refresh()->status)->toBe('queued')
        ->and($request->refresh()->status)->toBe('received');
});

it('gives the login data of a young adult to nobody but that login', function (): void {
    [$user, , , $child] = RightsFixtures::family();
    [$request, $job] = RightsFixtures::export($user, $child);
    // Between the ask and the job the child gets a login of their own, still in the family.
    $login = FlowsFixtures::patient();
    $own = Person::query()->where('user_id', $login->id)->sole();
    DB::table('persons')->where('id', $own->id)->update(['user_id' => null]);
    DB::table('persons')->where('id', $child->id)->update(['user_id' => $login->id, 'preferred_language' => 'en']);

    xfcRun($job);

    expect($job->refresh()->status)->toBe('ready');
    $zip = RightsFixtures::zip((string) $job->file_id);
    expect($zip['summary.html'])->not->toContain('Sign-in and devices')
        ->and(implode("\n", $zip))->not->toContain(substr((string) $login->phone_enc, -8));
});

/* The answer with the file. */

it('uses up no download when the store does not give the file', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    xfcRun($job);
    RightsFixtures::cleanFiles();

    $status = PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], PeopleFixtures::app($user, stepUp: true))->getStatusCode();

    expect($status)->toBeGreaterThanOrEqual(500)
        ->and((int) $job->refresh()->download_count)->toBe(0)
        ->and(DB::table('access_logs')->where('subject_id', $request->id)->count())->toBe(0)
        ->and(AccessFixtures::audits('export.downloaded'))->toBe([]);
});

it('answers the app with headers that keep the file and the list out of every cache and every page', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    xfcRun($job);
    $headers = PeopleFixtures::app($user, stepUp: true);

    $file = PeopleFixtures::api('get', "/api/v1/me/data-requests/{$request->id}/download", [], $headers)->assertOk();
    $list = PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $headers)->assertOk();

    expect((string) $file->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $file->headers->get('Content-Security-Policy'))->toContain('sandbox')
        ->and((string) $list->headers->get('Cache-Control'))->toContain('no-store');
});

it('keeps both download addresses on the plain limit of the caller', function (): void {
    $routes = array_values(array_filter(app('router')->getRoutes()->getRoutes(), fn (Route $route): bool => str_ends_with($route->uri(), 'data-requests/{req}/download')));

    expect($routes)->toHaveCount(2);
    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('throttle:api')->not->toContain('throttle:exports');
    }
});

it('answers a HEAD as the download would, without using one up', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    PeopleFixtures::web($user, stepUp: true);
    app()->forgetScopedInstances();
    test()->call('HEAD', "/app/data-requests/{$request->id}/download")->assertStatus(303);
    xfcRun($job);
    PeopleFixtures::web($user, stepUp: true);
    app()->forgetScopedInstances();

    $web = test()->call('HEAD', "/app/data-requests/{$request->id}/download");
    $app = PeopleFixtures::api('head', "/api/v1/me/data-requests/{$request->id}/download", [], PeopleFixtures::app($user, stepUp: true));
    PeopleFixtures::api('head', "/api/v1/me/data-requests/{$request->id}/download", [], PeopleFixtures::app($user))->assertForbidden();

    expect([$web->getStatusCode(), $app->getStatusCode()])->toBe([200, 200])
        ->and($web->headers->get('Content-Type'))->toBe('application/zip')
        ->and((int) $job->refresh()->download_count)->toBe(0)
        ->and(DB::table('access_logs')->where('subject_id', $request->id)->count())->toBe(0)
        ->and(AccessFixtures::audits('export.downloaded'))->toBe([]);
});
