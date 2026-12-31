<?php

declare(strict_types=1);

use App\Modules\Foundation\Backups\MomentOfTheSource;
use App\Modules\Foundation\Models\BackupRun;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

/*
 * The book of the copies (plan-WP-25 decisions 1, 2 and 6). The copying itself is done by programs beside the app, which hold the key;
 * they ask here what to do and say here what became of it. The clock starts on Friday 15 January 2027.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->app->instance(MomentOfTheSource::class, new class implements MomentOfTheSource
    {
        public function take(): array
        {
            return ['lsn' => '0/3000060', 'tables' => ['persons' => 2, 'users' => 3]];
        }
    });
});

/** @return array<string, mixed>|null what the program outside reads; null when it said nothing */
function w25b_begin(string $what): ?array
{
    Artisan::call('backup:begin', ['what' => $what]);
    $said = trim(Artisan::output());

    return $said === '' ? null : json_decode($said, true, flags: JSON_THROW_ON_ERROR);
}

/** @param  array<string, mixed>  $with */
function w25b_end(string $id, array $with = []): int
{
    return Artisan::call('backup:end', ['run' => $id, ...$with]);
}

it('starts with a full copy, goes on with what changed, and takes a full one on its day again', function (): void {
    $kinds = [];
    foreach (range(1, 10) as $night) {
        $run = w25b_begin('database');
        $kinds[$this->clock->now()->format('D')][] = $run['kind'];
        w25b_end($run['id'], ['--label' => "copy-{$night}", '--size' => 5]);
        $this->clock->advance('1 day');
    }

    expect($kinds)->toBe(['Fri' => ['db_full', 'db_diff'], 'Sat' => ['db_diff', 'db_diff'], 'Sun' => ['db_full', 'db_full'], 'Mon' => ['db_diff'], 'Tue' => ['db_diff'], 'Wed' => ['db_diff'], 'Thu' => ['db_diff']]);
});

it('takes a full copy again when the last one failed or is too old, whatever the day', function (): void {
    $run = w25b_begin('database');
    w25b_end($run['id'], ['--failed' => 'no_room']);
    expect(w25b_begin('database')['kind'])->toBe('db_full')->and(BackupRun::query()->findOrFail($run['id'])->only(['status', 'error', 'row_counts']))->toBe(['status' => 'failed', 'error' => 'no_room', 'row_counts' => null]);
});

it('writes down what stood in the tables, and where in the log that was', function (): void {
    $run = w25b_begin('database');
    // The store keeps one full copy beyond the days it is told, and there is one a week: 27 and 8 are the 35 we promise.
    expect($run['expire_days'])->toBe(27);
    w25b_end($run['id'], ['--label' => '20270115-030000F', '--size' => 1234]);

    $kept = BackupRun::query()->findOrFail($run['id']);
    expect($kept->only(['status', 'label', 'size_bytes', 'row_counts']))->toEqual(['status' => 'ok', 'label' => '20270115-030000F', 'size_bytes' => 1234, 'row_counts' => ['lsn' => '0/3000060', 'tables' => ['persons' => 2, 'users' => 3]]])
        ->and($kept->data_until?->equalTo($this->clock->now()))->toBeTrue();
});

it('lets nobody end a run twice, nor say more than a short word about a failure', function (): void {
    $run = w25b_begin('database');
    expect(w25b_end($run['id'], ['--failed' => 'Password of dorodi is wrong']))->not->toBe(0);
    w25b_end($run['id'], ['--failed' => 'no_room']);
    expect(w25b_end($run['id'], ['--label' => 'x', '--size' => 1]))->not->toBe(0)->and(BackupRun::query()->findOrFail($run['id'])->status)->toBe('failed');
});

it('says no while one is running, and ends one that nobody ended', function (): void {
    w25b_begin('database');
    expect(Artisan::call('backup:begin', ['what' => 'database']))->not->toBe(0);
    $this->clock->advance('13 hours');

    expect(w25b_begin('database')['kind'])->toBe('db_full')->and(DB::table('backup_runs')->orderBy('started_at')->pluck('status')->all())->toBe(['failed', 'running']);
});

it('asks for the restore on its day, or when the last good one is a week old, and hands over what must stand there', function (): void {
    $run = w25b_begin('database');
    w25b_end($run['id'], ['--label' => 'first', '--size' => 5]);
    $drill = w25b_begin('drill');
    expect($drill)->toMatchArray(['kind' => 'restore_drill', 'label' => 'first', 'lsn' => '0/3000060', 'expect' => ['tables' => ['persons' => 2, 'users' => 3], 'files_until' => null]]);
    w25b_end($drill['id'], ['--proof' => json_encode(['problems' => [], 'rows' => 5])]);
    expect(BackupRun::query()->findOrFail($drill['id'])->only(['status', 'proof']))->toEqual(['status' => 'ok', 'proof' => ['problems' => [], 'rows' => 5]])
        ->and(w25b_begin('drill'))->toBeNull();

    // Tuesday.
    $this->clock->advance('4 days');
    expect(w25b_begin('drill'))->not->toBeNull();
});

it('writes down a restore that found something as failed, and one without a copy too', function (): void {
    expect(Artisan::call('backup:begin', ['what' => 'drill']))->not->toBe(0)->and(DB::table('backup_runs')->value('error'))->toBe('no_copy');
    $run = w25b_begin('database');
    w25b_end($run['id'], ['--label' => 'first', '--size' => 5]);
    $drill = w25b_begin('drill');
    w25b_end($drill['id'], ['--proof' => json_encode(['problems' => ['rows' => ['persons']]])]);

    expect(BackupRun::query()->findOrFail($drill['id'])->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'drill_found_problems']);
});

it('ends no drill without a proof', function (): void {
    $run = w25b_begin('database');
    w25b_end($run['id'], ['--label' => 'first', '--size' => 5]);
    $drill = w25b_begin('drill');

    expect(w25b_end($drill['id'], ['--label' => 'x']))->not->toBe(0)->and(BackupRun::query()->findOrFail($drill['id'])->status)->toBe('running');
});
