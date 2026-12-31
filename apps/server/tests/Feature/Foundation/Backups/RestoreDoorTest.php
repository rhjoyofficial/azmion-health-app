<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Foundation\Backups\BackupsCheck;
use App\Modules\Foundation\Backups\OutsideLog;
use App\Modules\Foundation\Jobs\ShipDeletionLogJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;

/*
 * When the app shuts itself (plan-WP-25 decision 14). What does not fit together shuts it; a disk that is away for a moment does not shut a
 * clinic that works, but nobody starts a server on it.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    config(['core.backup.outside_disk' => 'outside', 'app.maintenance.driver' => 'array']);
    $this->disk = Storage::fake('outside');
    DeletionFixtures::everythingIsBuilt();
    ErasureFixtures::templates();
    foreach ([1, 2, 3] as $hour) {
        app()->call([new ShipDeletionLogJob, 'handle']);
    }
});

/** One more file outside, that this database knows nothing about. */
function w25d_outside(array $lines = []): string
{
    $number = count(Storage::disk('outside')->files('deletion-log')) + 1;

    return app(OutsideLog::class)->write($number, CarbonImmutable::parse('2027-01-15 07:00:00+00'), app(OutsideLog::class)->read($number - 1)['sha256'], $lines);
}

function w25d_path(int $number): string
{
    return sprintf('deletion-log/%010d.jsonl', $number);
}

function w25d_isOpen(): bool
{
    return ! app()->isDownForMaintenance();
}

/** @return array{0: int, 1: bool} the exit code, and whether the app is open after it */
function w25d_door(bool $start = false): array
{
    return [Artisan::call('restore:door', $start ? ['--start' => true] : []), w25d_isOpen()];
}

it('is open while all is as it was written', function (): void {
    expect(w25d_door())->toBe([0, true])->and(w25d_door(start: true))->toBe([0, true]);
});

it('shuts when a file is missing between ours and the last one', function (): void {
    w25d_outside();
    w25d_outside();
    $this->disk->delete(w25d_path(4));

    expect(w25d_door())->toBe([1, false]);
});

it('shuts when the last file we sent is not there as we sent it', function (Closure $spoil): void {
    $spoil($this->disk);

    expect(w25d_door())->toBe([1, false])->and(app(BackupsCheck::class)->red()['backup_deletions'])->toBe('the list of deletions is not whole');
})->with([
    'gone' => [fn ($disk) => $disk->delete(w25d_path(3))],
    'an older one gone' => [fn ($disk) => $disk->delete(w25d_path(2))],
    'changed' => [fn ($disk) => $disk->append(w25d_path(3), 'x')],
    'another one' => [function ($disk): void {
        $disk->delete(w25d_path(3));
        app(OutsideLog::class)->write(3, CarbonImmutable::parse('2027-01-15 05:00:00+00'), app(OutsideLog::class)->read(2)['sha256'], []);
    }],
]);

it('goes on when the disk is away, says it is red, starts no server, and sends nothing to a place that is empty', function (): void {
    foreach ($this->disk->allFiles() as $file) {
        $this->disk->delete($file);
    }

    expect(w25d_door())->toBe([0, true])->and(w25d_door(start: true))->toBe([1, true])
        ->and(app(BackupsCheck::class)->red()['backup_deletions'])->toBe('the list of deletions cannot be reached')
        ->and(fn () => app()->call([new ShipDeletionLogJob, 'handle']))->toThrow(RuntimeException::class, 'cannot be reached')
        ->and($this->disk->allFiles())->toBe([]);
});

it('shuts when the database runs on another line of its log than the last file, also when nothing outside is new', function (): void {
    $hash = w25d_outside();
    $last = DB::table('deletion_shipments')->orderByDesc('number')->first();
    DB::table('deletion_shipments')->insert(['number' => 4, 'until' => '2027-01-15 07:00:00+00', 'rows' => 0, 'sha256' => $hash, 'previous_sha256' => $last->sha256, 'timeline' => 'FFFFFFFF']);

    expect(w25d_door())->toBe([1, false])
        ->and(Artisan::call('restore:replay', ['--stopped-at' => '2027-01-15T12:30+06:00']))->toBe(0)
        ->and(w25d_door())->toBe([0, true]);
    app()->call([new ShipDeletionLogJob, 'handle']);
    expect(w25d_door())->toBe([0, true])->and(DB::table('deletion_shipments')->max('number'))->toBe(5);
});

it('stays open after a replay, and the next hour takes the files of the lost time over', function (): void {
    w25d_outside();
    w25d_outside();
    expect(w25d_door())->toBe([1, false])->and(Artisan::call('restore:replay', ['--stopped-at' => '2027-01-15T12:30+06:00']))->toBe(0)
        ->and(w25d_door())->toBe([0, true]);

    app()->call([new ShipDeletionLogJob, 'handle']);
    expect(DB::table('deletion_shipments')->max('number'))->toBe(6)->and(w25d_door())->toBe([0, true]);
});

it('writes to every admin before it shuts', function (): void {
    $admin = AccessFixtures::staff(['ADM']);
    w25d_outside();
    w25d_outside([['id' => (string) Str::uuid7()]]);

    expect(w25d_door())->toBe([1, false])
        ->and(Notification::query()->where('user_id', $admin->id)->where('template_key', 'staff.backup_deletions_red')->count())->toBe(1)
        ->and(w25d_door())->toBe([1, false])
        ->and(Notification::query()->where('user_id', $admin->id)->where('template_key', 'staff.backup_deletions_red')->count())->toBe(1);
});
