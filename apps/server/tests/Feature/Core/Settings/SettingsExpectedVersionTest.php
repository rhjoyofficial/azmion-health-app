<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Settings\Models\Setting;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingChangedMeanwhile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 decision 4: two admins never overwrite each other silently. set(), clear() and cancel() take the
 * settings.version of the level the page showed (0 when the level holds nothing yet); it is compared after the write
 * lock and the row lock, and a mismatch throws SettingChangedMeanwhile, which answers the one `stale_write` of
 * decision 53. The two-connection race is in tests/Feature/Schema/Concurrency/Wp09RaceTest.php (Settings).
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot();
    $this->target = SettingsFixtures::targets();
    $this->settings = app(SettingsService::class);
    $this->key = SettingsFixtures::KEY;
});

it('reads the version of a level: 0 while it holds nothing, then the count of its writes', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);

    expect($this->settings->version($this->key, SettingScope::global()))->toBe(0)
        ->and($this->settings->version($this->key, $doctor))->toBe(0);

    $this->settings->set($this->key, 20, SettingScope::global(), 'base', expectedVersion: 0);
    $this->settings->set($this->key, 40, $doctor, 'doctor', expectedVersion: 0);
    $this->clock->advance('1 second');
    $this->settings->set($this->key, 21, SettingScope::global(), 'again', expectedVersion: 1);

    expect($this->settings->version($this->key, SettingScope::global()))->toBe(2)
        ->and($this->settings->version($this->key, $doctor))->toBe(1)
        ->and($this->settings->int($this->key))->toBe(21);
});

it('refuses a set from a page older than the last write, and writes nothing', function (): void {
    $this->settings->set($this->key, 20, SettingScope::global(), 'first admin');
    $this->clock->advance('1 second');

    expect(fn () => $this->settings->set($this->key, 30, SettingScope::global(), 'second admin, old page', expectedVersion: 0))
        ->toThrow(SettingChangedMeanwhile::class)
        ->and(SettingChange::query()->count())->toBe(1)
        ->and(Setting::query()->sole()->version)->toBe(1)
        ->and($this->settings->int($this->key))->toBe(20);
});

it('refuses a clear and a cancel from an older page', function (): void {
    $doctor = SettingScope::doctor($this->target['doctor']);
    $this->settings->set($this->key, 40, $doctor, 'doctor');
    $this->settings->set($this->key, 25, SettingScope::global(), 'later', CarbonImmutable::parse('2027-02-01 00:00:00'));
    $scheduled = SettingChange::query()->where('scope_type', 'global')->sole();
    $this->clock->advance('1 second');
    $this->settings->set($this->key, 45, $doctor, 'doctor again');
    $this->settings->set($this->key, 22, SettingScope::global(), 'global now');

    expect(fn () => $this->settings->clear($this->key, $doctor, 'r', expectedVersion: 1))
        ->toThrow(SettingChangedMeanwhile::class)
        ->and(fn () => $this->settings->cancel($scheduled->id, 'r', expectedVersion: 1))
        ->toThrow(SettingChangedMeanwhile::class)
        ->and(SettingChange::query()->whereIn('action', ['clear', 'cancel'])->count())->toBe(0);

    $this->settings->clear($this->key, $doctor, 'r', expectedVersion: 2);
    $this->settings->cancel($scheduled->id, 'r', expectedVersion: 2);

    expect(SettingChange::query()->whereIn('action', ['clear', 'cancel'])->count())->toBe(2)
        ->and($this->settings->version($this->key, $doctor))->toBe(3)
        ->and($this->settings->version($this->key, SettingScope::global()))->toBe(3);
});

it('lets a write without an expected version through, as seeders and jobs write (asSystem)', function (): void {
    $this->settings->set($this->key, 20, SettingScope::global(), 'base');
    $this->clock->advance('1 second');

    $this->settings->asSystem()->set($this->key, 30, SettingScope::global(), 'job');

    expect($this->settings->int($this->key))->toBe(30);
});

it('answers the one stale_write of decision 53 (409, the shared words)', function (): void {
    $request = Request::create('/admin/settings/test.minutes', 'PUT');

    $response = (new SettingChangedMeanwhile)->render($request);

    expect($response->getStatusCode())->toBe(409)
        ->and(json_decode((string) $response->getContent(), true)['code'])->toBe(StaleWrite::CODE)
        ->and(json_decode((string) $response->getContent(), true)['title'])->toBe((string) __(StaleWrite::WORDS));
});

it('compares the version after the lock, inside the write, never before it', function (): void {
    $this->settings->set($this->key, 20, SettingScope::global(), 'base');
    $this->clock->advance('1 second');

    // A write that commits between the page load and the save (here: inside the same test transaction, before the save).
    DB::transaction(fn () => $this->settings->set($this->key, 25, SettingScope::global(), 'someone else', expectedVersion: 1));

    expect(fn () => $this->settings->set($this->key, 30, SettingScope::global(), 'me', expectedVersion: 1))
        ->toThrow(SettingChangedMeanwhile::class)
        ->and($this->settings->int($this->key))->toBe(25);
});
