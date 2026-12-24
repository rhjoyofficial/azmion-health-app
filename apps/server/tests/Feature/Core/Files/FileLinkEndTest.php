<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
 * The optional end of a file link (plan-WP-11 decision 14): a doctor's right to open an own document ends at a fixed
 * time, and a link made a minute before that end must not live five minutes past it. The end can only shorten a link:
 * nothing is served at the end itself or after it, and a caller that names no end gets the link it always got.
 * Runs against the test buckets of the real store, as FileStoreTest does; every object is removed afterwards.
 */

const WP11K_PNG = "\x89PNG\r\n\x1A\nwp11k-picture-bytes";

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $this->actingAs(User::factory()->create());
    Route::get('/_kit/wp11k/{file}', fn (Request $request, string $file) => app(FileStore::class)
        ->serve($request, StoredFile::query()->findOrFail($file), fn (StoredFile $f): bool => true))
        ->name('kit.wp11k.show');
    Route::getRoutes()->refreshNameLookups();
    $this->files = app(FileStore::class);
    $this->file = $this->files->store(ObjectPath::vault((string) Person::factory()->create()->id), WP11K_PNG);
    // files.url_minutes as seeded is 5: the default life of a link here ends 06:05:00, the last second included.
});

afterEach(function (): void {
    $disk = Storage::build(['bucket' => Bucket::Vault->s3Name(), 'throw' => true] + config('filesystems.disks.s3'));
    foreach (StoredFile::query()->get() as $file) {
        $disk->delete($file->object_key);
    }
});

/** The time a link stops working, as it is written in the link. */
function wp11k_expires(string $url): int
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return (int) $query['expires'];
}

it('closes a link at its end, not at the end of files.url_minutes', function (): void {
    $url = $this->files->link($this->file, 'kit.wp11k.show', [], CarbonImmutable::parse('2027-01-15 06:02:00'));

    $this->clock->set('2027-01-15 06:01:59');
    expect($this->get($url)->assertOk()->streamedContent())->toBe(WP11K_PNG);
    $this->clock->set('2027-01-15 06:02:00');
    $this->get($url)->assertForbidden();
    $this->clock->set('2027-01-15 06:04:00');
    $this->get($url)->assertForbidden();
});

it('never serves at or after an end that falls inside a second', function (): void {
    $url = $this->files->link($this->file, 'kit.wp11k.show', [], CarbonImmutable::parse('2027-01-15 06:02:00.400000'));

    $this->clock->set('2027-01-15 06:01:59.900000');
    $this->get($url)->assertOk();
    $this->clock->set('2027-01-15 06:02:00.400000');
    $this->get($url)->assertForbidden();
});

it('never makes a link live longer: a later end changes nothing', function (string $end): void {
    $plain = $this->files->link($this->file, 'kit.wp11k.show');
    $url = $this->files->link($this->file, 'kit.wp11k.show', [], CarbonImmutable::parse($end));

    expect($url)->toBe($plain)
        ->and(wp11k_expires($url))->toBe(CarbonImmutable::parse('2027-01-15 06:05:00')->getTimestamp());
    $this->clock->set('2027-01-15 06:05:01');
    $this->get($url)->assertForbidden();
})->with(['just after' => '2027-01-15 06:05:01', 'the next day' => '2027-01-16 06:00:00', 'years later' => '2040-01-01 00:00:00']);

it('is closed at the end when the end is the very time the link would have ended', function (): void {
    $url = $this->files->link($this->file, 'kit.wp11k.show', [], CarbonImmutable::parse('2027-01-15 06:05:00'));

    $this->clock->set('2027-01-15 06:04:59');
    $this->get($url)->assertOk();
    $this->clock->set('2027-01-15 06:05:00');
    $this->get($url)->assertForbidden();
});

it('gives no link at all when the end is now or past', function (string $end): void {
    $made = null;
    expect(function () use (&$made, $end): void {
        $made = $this->files->link($this->file, 'kit.wp11k.show', [], CarbonImmutable::parse($end));
    })->toThrow(FileUnavailable::class, 'may no longer be opened')
        ->and($made)->toBeNull();
})->with(['now' => '2027-01-15 06:00:00', 'a second ago' => '2027-01-15 05:59:59', 'last year' => '2026-01-15 06:00:00']);

it('reads the end as a moment, whatever time zone it is written in', function (): void {
    $url = $this->files->link($this->file, 'kit.wp11k.show', [], CarbonImmutable::parse('2027-01-15 12:02:00', 'Asia/Dhaka'));

    expect(wp11k_expires($url))->toBe(CarbonImmutable::parse('2027-01-15 06:01:59', 'UTC')->getTimestamp());
});

it('cannot be made longer by hand: the end is under the signature', function (): void {
    $url = $this->files->link($this->file, 'kit.wp11k.show', [], CarbonImmutable::parse('2027-01-15 06:02:00'));
    $expires = wp11k_expires($url);

    $this->clock->set('2027-01-15 06:02:30');
    $this->get(str_replace("expires={$expires}", 'expires='.($expires + 120), $url))->assertForbidden();
});

it('leaves a link with no end exactly as it was, other parameters included', function (): void {
    $plain = $this->files->link($this->file, 'kit.wp11k.show', ['page' => 2]);
    $named = $this->files->link($this->file, 'kit.wp11k.show', ['page' => 2], null);

    expect($named)->toBe($plain)
        ->and($plain)->toContain('page=2')
        ->and(wp11k_expires($plain))->toBe(CarbonImmutable::parse('2027-01-15 06:05:00')->getTimestamp());
    $this->clock->set('2027-01-15 06:05:00');
    $this->get($plain)->assertOk();
});
