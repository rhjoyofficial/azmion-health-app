<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Backups\BackupBook;
use App\Modules\Foundation\Backups\BackupRefused;
use App\Modules\Foundation\Backups\FilesCopy;
use App\Modules\Foundation\Models\BackupRun;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AccessFixtures;
use Tests\Support\LocalBuckets;

/*
 * The files belong to a backup as much as the database (plan-WP-25 decision 3): each night what is new is copied as it lies there, sealed.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    LocalBuckets::use();
    config(['core.backup.outside_disk' => 'outside']);
    $this->copies = Storage::fake('outside');
    $this->person = Person::factory()->create();
});

function w25f_store(Person $person, string $words, ?ObjectPath $path = null): StoredFile
{
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, $words);
    rewind($stream);

    return app(FileStore::class)->storeGenerated($path ?? ObjectPath::vault($person->id), $stream, 'application/pdf', ownerPersonId: $person->id);
}

function w25f_path(StoredFile $file): string
{
    return "files/{$file->bucket->value}/{$file->object_key}";
}

it('copies new files as they lie there, sealed, once', function (): void {
    $file = w25f_store($this->person, 'sugar 8.1');
    expect(Artisan::call('backup:files'))->toBe(0);

    $sealed = $this->copies->get(w25f_path($file));
    expect($sealed)->toBe(LocalBuckets::disk(Bucket::Vault)->get($file->object_key))->not->toContain('sugar 8.1')
        ->and(BackupRun::query()->where('kind', 'files_copy')->sole()->only(['status', 'row_counts']))->toEqual(['status' => 'ok', 'row_counts' => ['copied' => 1, 'removed' => 0, 'missing' => 0]]);

    $this->copies->put(w25f_path($file), $sealed.'');
    $this->clock->advance('1 day');
    Artisan::call('backup:files');
    expect(BackupRun::query()->where('kind', 'files_copy')->latest('started_at')->first()?->row_counts['copied'])->toBe(0);
});

it('copies nothing that is made for a while', function (): void {
    w25f_store($this->person, 'an export', ObjectPath::export($this->person->id));
    Artisan::call('backup:files');

    expect($this->copies->allFiles('files'))->toBe([]);
});

it('takes along what a night missed', function (): void {
    $file = w25f_store($this->person, 'one');
    Artisan::call('backup:files');
    $this->copies->delete(w25f_path($file));
    BackupRun::query()->where('kind', 'files_copy')->update(['status' => 'failed']);
    $this->clock->advance('3 days');
    $second = w25f_store($this->person, 'two');
    Artisan::call('backup:files');

    expect($this->copies->exists(w25f_path($file)))->toBeTrue()->and($this->copies->exists(w25f_path($second)))->toBeTrue();
});

it('is red when a file of the list is not in its store, and copies the others', function (): void {
    $gone = w25f_store($this->person, 'one');
    $there = w25f_store($this->person, 'two');
    LocalBuckets::disk(Bucket::Vault)->delete($gone->object_key);

    expect(Artisan::call('backup:files'))->not->toBe(0)->and($this->copies->exists(w25f_path($there)))->toBeTrue()
        ->and(BackupRun::query()->sole()->only(['status', 'error', 'row_counts']))->toEqual(['status' => 'failed', 'error' => 'files_missing', 'row_counts' => ['copied' => 1, 'removed' => 0, 'missing' => 1]]);
});

it('keeps a deleted file for as many days as every copy, and takes it away then; nothing else goes', function (): void {
    [$file, $stays] = [w25f_store($this->person, 'one'), w25f_store($this->person, 'two')];
    Artisan::call('backup:files');
    app(FileStore::class)->delete($file);
    foreach (range(1, 34) as $day) {
        $this->clock->advance('1 day');
    }
    Artisan::call('backup:files');
    expect($this->copies->exists(w25f_path($file)))->toBeTrue();

    $this->clock->advance('2 days');
    Artisan::call('backup:files');
    expect($this->copies->exists(w25f_path($file)))->toBeFalse()->and($this->copies->exists(w25f_path($stays)))->toBeTrue()
        ->and(DB::table('backup_runs')->orderByDesc('started_at')->value('row_counts'))->toContain('"removed": 1');
});

it('never touches the list of deletions: the door wants every file of it, from the first one on', function (): void {
    $this->copies->put('deletion-log/0000000001.jsonl', 'the first hour');
    $file = w25f_store($this->person, 'one');
    Artisan::call('backup:files');
    app(FileStore::class)->delete($file);
    $this->clock->advance('400 days');
    Artisan::call('backup:files');

    expect($this->copies->exists(w25f_path($file)))->toBeFalse()->and($this->copies->get('deletion-log/0000000001.jsonl'))->toBe('the first hour');
});

it('takes a deleted file away also after some nights that failed', function (): void {
    $file = w25f_store($this->person, 'one');
    Artisan::call('backup:files');
    app(FileStore::class)->delete($file);
    $this->clock->advance('60 days');
    Artisan::call('backup:files');

    expect($this->copies->exists(w25f_path($file)))->toBeFalse();
});

function w25f_running(int $startedMinutesAgo, int $movedMinutesAgo): BackupRun
{
    $now = test()->clock->now();

    return BackupRun::factory()->create(['kind' => 'files_copy', 'target' => 'files', 'status' => 'running', 'started_at' => $now->subMinutes($startedMinutesAgo),
        'finished_at' => null, 'error' => null, 'updated_at' => $now->subMinutes($movedMinutesAgo)]);
}

it('takes a run that was killed for broken before the next hour but one, and copies', function (): void {
    $killed = w25f_running(60, 46);
    $file = w25f_store($this->person, 'after the kill');

    expect(Artisan::call('backup:files'))->toBe(0)
        ->and($killed->refresh()->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'never_finished'])
        ->and($this->copies->exists(w25f_path($file)))->toBeTrue();
});

it('leaves a long run alone that still moves', function (): void {
    $long = w25f_running(5 * 60, 44);

    expect(Artisan::call('backup:files'))->toBe(1)->and($long->refresh()->status)->toBe('running');
});

it('says at the files it looks at that it still moves, and stops when it was taken for broken', function (): void {
    $book = app(BackupBook::class);
    $run = w25f_running(60, 30);
    $book->stillGoing($run->id);
    expect($run->refresh()->updated_at->equalTo($this->clock->now()))->toBeTrue();

    $run->forceFill(['status' => 'failed'])->save();
    expect(fn () => $book->stillGoing($run->id))->toThrow(BackupRefused::class);

    w25f_store($this->person, 'one');
    $two = w25f_store($this->person, 'two');
    $seen = 0;
    $count = function () use (&$seen): void {
        $seen++;
    };
    app(FilesCopy::class)->add(null, $count);
    expect($seen)->toBe(2);
    DB::table('files')->where('id', $two->id)->update(['deleted_at' => $this->clock->now()->subDays(40)]);
    app(FilesCopy::class)->removeDeleted(null, $this->clock->now(), 35, $count);
    expect($seen)->toBe(3);
});

it('gives the sign also when the command runs', function (): void {
    w25f_store($this->person, 'one');
    $signs = 0;
    DB::listen(function ($query) use (&$signs): void {
        $signs += preg_match('/^update "backup_runs" set "updated_at" = \?/', $query->sql);
    });

    expect(Artisan::call('backup:files'))->toBe(0)->and($signs)->toBe(1);
});
