<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Foundation\Backups\BackupsCheck;
use App\Modules\Foundation\Backups\OutsideLog;
use App\Modules\Foundation\Jobs\WatchBackupsJob;
use App\Modules\Foundation\Models\BackupRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AccessFixtures;
use Tests\Support\MessageFixtures;

/*
 * A backup that is missing, old or not to be restored turns the health line red and is told to every admin (plan-WP-25; main, 31 Dec 2026).
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->clock = MessageFixtures::boot('2027-01-15 06:00:00');
    config(['core.backup.outside_disk' => 'outside']);
    Storage::fake('outside');
    $this->admin = AccessFixtures::staff(['ADM']);
    $this->finance = AccessFixtures::staff(['FIN']);
});

/** Everything as it should be, as of the clock. The log of the test database is not kept, so that part is always told. */
function w25w_well(object $test): void
{
    foreach (['db_full', 'files_copy', 'restore_drill'] as $kind) {
        BackupRun::factory()->create(['kind' => $kind, 'status' => 'ok', 'started_at' => $test->clock->now(), 'finished_at' => $test->clock->now()]);
    }
    $last = DB::table('deletion_shipments')->orderByDesc('number')->first();
    $number = $last === null ? 1 : $last->number + 1;
    $hash = app(OutsideLog::class)->write($number, $test->clock->now(), $last?->sha256, []);
    DB::table('deletion_shipments')->insert(['number' => $number, 'until' => $test->clock->now(), 'rows' => 0, 'sha256' => $hash, 'previous_sha256' => $last?->sha256,
        'timeline' => DB::scalar('SELECT left(pg_walfile_name(pg_current_wal_lsn()), 8)')]);
}

/** @return array<string, string> */
function w25w_red(): array
{
    return array_diff(app(BackupsCheck::class)->red(), ['the running log is not kept']);
}

/** @return array<string, int> notices of the admin by their key, without the database, whose log no test keeps */
function w25w_told(object $test): array
{
    app()->call([new WatchBackupsJob, 'handle']);
    $told = Notification::query()->where('user_id', $test->admin->id)->where('template_key', 'like', 'staff.backup%')->pluck('template_key')->countBy()->all();
    unset($told['staff.backup_database_red']);
    ksort($told);

    return $told;
}

it('is red without a copy, without a restore, and without the list of deletions', function (): void {
    expect(app(BackupsCheck::class)->red())->toBe([
        'backup_database' => 'the copy of the database was never made', 'backup_files' => 'the copy of the files was never made',
        'backup_restore' => 'the weekly restore was never made', 'backup_deletions' => 'the list of deletions was never sent out',
    ])->and(fn () => app(BackupsCheck::class)->run())->toThrow(RuntimeException::class, 'the copy of the database was never made');
    w25w_well($this);
    expect(w25w_red())->toBe([]);
});

it('is red when one is too old', function (string $after, array $red): void {
    w25w_well($this);
    $this->clock->advance($after);

    expect(array_keys(w25w_red()))->toBe($red);
})->with([
    'three hours' => ['3 hours', []],
    'more than three hours' => ['3 hours 1 minute', ['backup_files', 'backup_deletions']],
    'a night and three hours' => ['27 hours', ['backup_database', 'backup_files', 'backup_deletions']],
    'more than eight days' => ['8 days 1 minute', ['backup_database', 'backup_files', 'backup_restore', 'backup_deletions']],
]);

it('is red when the last one failed, however young the good one before it is; a running one says nothing yet', function (string $kind, string $part): void {
    w25w_well($this);
    $this->clock->advance('10 minutes');
    $run = BackupRun::factory()->create(['kind' => $kind, 'status' => 'running', 'started_at' => $this->clock->now()]);
    expect(w25w_red())->toBe([]);
    $run->forceFill(['status' => 'failed', 'error' => 'no_room', 'finished_at' => $this->clock->now()])->save();

    expect(array_keys(w25w_red()))->toBe([$part]);
})->with([['db_diff', 'backup_database'], ['files_copy', 'backup_files'], ['restore_drill', 'backup_restore']]);

it('tells every admin at once, once a day while it stays red, and once when it is well again', function (): void {
    w25w_well($this);
    expect(w25w_told($this))->toBe([]);
    $this->clock->advance('10 minutes');
    BackupRun::factory()->create(['kind' => 'restore_drill', 'status' => 'failed', 'error' => 'drill_found_problems', 'started_at' => $this->clock->now(), 'finished_at' => $this->clock->now()]);
    expect(w25w_told($this))->toBe(['staff.backup_restore_red' => 1])->and(w25w_told($this))->toBe(['staff.backup_restore_red' => 1]);

    foreach ([2, 3] as $times) {
        $this->clock->advance('1 day');
        w25w_well($this);
        BackupRun::factory()->create(['kind' => 'restore_drill', 'status' => 'failed', 'error' => 'no_room', 'started_at' => $this->clock->now()->addSecond(), 'finished_at' => $this->clock->now()]);
        expect(w25w_told($this))->toBe(['staff.backup_restore_red' => $times]);
    }

    $this->clock->advance('10 minutes');
    w25w_well($this);
    expect(w25w_told($this))->toBe(['staff.backup_restore_red' => 3, 'staff.backup_well' => 1])->and(w25w_told($this))->toBe(['staff.backup_restore_red' => 3, 'staff.backup_well' => 1])
        ->and(Notification::query()->where('user_id', $this->finance->id)->where('template_key', 'like', 'staff.backup%')->count())->toBe(0);
});

it('tells it again when it turns red a second time on the same day', function (): void {
    foreach ([1, 2] as $times) {
        w25w_well($this);
        w25w_told($this);
        $this->clock->advance('10 minutes');
        BackupRun::factory()->create(['kind' => 'files_copy', 'status' => 'failed', 'error' => 'files_missing', 'started_at' => $this->clock->now(), 'finished_at' => $this->clock->now()]);
        expect(w25w_told($this)['staff.backup_files_red'])->toBe($times);
        $this->clock->advance('10 minutes');
    }
});
