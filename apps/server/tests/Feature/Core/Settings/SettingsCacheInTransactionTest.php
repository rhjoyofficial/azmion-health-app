<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Core\Settings\VersionedCache;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 decision 5b: VersionedCache::remember() reads through, storing nothing, while the connection is inside a
 * transaction. A reader in a REPEATABLE READ transaction that began before a writer committed would otherwise load
 * the old rows after the writer's token change and keep them under the NEW token for core.settings.cache_seconds.
 * Every Feature test runs inside the RefreshDatabase transaction, so here the cache must never be used; the cache
 * itself is proven with real commits in tests/Feature/Schema/Concurrency/SettingsCacheCommittedTest.php, and the
 * two-connection reader in Wp09RaceTest.php (Settings).
 */

beforeEach(function (): void {
    $this->cacheDir = storage_path('framework/cache/test-settings-tx-'.bin2hex(random_bytes(4)));
    config(['cache.default' => 'file', 'cache.stores.file.path' => $this->cacheDir]);
    Cache::forgetDriver('file');
    $this->clock = SettingsFixtures::boot();
});

afterEach(function (): void {
    File::deleteDirectory($this->cacheDir);
});

it('runs inside a transaction here (the RefreshDatabase one), which is what this file is about', function (): void {
    expect(DB::transactionLevel())->toBeGreaterThan(0);
});

it('reads through inside a transaction: the loader runs every time and nothing is stored', function (): void {
    $cache = new VersionedCache(app(CacheFactory::class), 'test:tx', 300);
    $calls = 0;
    $load = function () use (&$calls): array {
        $calls++;

        return ['n' => $calls];
    };

    $first = $cache->remember('group', 'item', $load);
    $second = $cache->remember('group', 'item', $load);

    expect($first)->toBe(['n' => 1])
        ->and($second)->toBe(['n' => 2])
        ->and($calls)->toBe(2)
        ->and(File::exists($this->cacheDir) ? File::allFiles($this->cacheDir) : [])->toBe([]);
});

it('serves a setting read inside a transaction from the table, never from an entry stored earlier', function (): void {
    $settings = app(SettingsService::class);
    expect($settings->int(SettingsFixtures::KEY))->toBe(15);

    // Behind the cache's back: only a read through sees it at once.
    DB::table('setting_definitions')->where('key', SettingsFixtures::KEY)->update(['default_value' => '19']);

    expect($settings->int(SettingsFixtures::KEY))->toBe(19)
        ->and(app()->build(SettingsService::class)->int(SettingsFixtures::KEY))->toBe(19);
});
