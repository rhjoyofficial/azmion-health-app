<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedChild;

/*
 * The settings cache, proven with real commits (plan-WP-09 decision 5b, review R5). Every Feature test runs inside
 * the RefreshDatabase transaction, and from decision 5b on VersionedCache::remember() reads through without storing
 * inside a transaction: no other test stores or reads a cache entry any more, so a broken or missing cache layer would
 * pass them all (the serializing-store trap of CLAUDE.md). This file runs in a forked child with its own connection
 * and no open transaction, on the file store: the first read stores the entry, a change made behind the cache's back
 * is not seen (a real hit that survived serialization), and a real write (set(), which calls changing()) is seen at
 * once, by this service and by a new one. Written green BEFORE decision 5b lands, so 5b cannot hide a broken cache.
 */

const SETTINGS_CACHE_COMMITTED_KEY = 'test.cache_committed';

it('stores a read in the file cache, serves it again from there, and drops it when a change commits', function (): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-settings-committed-'.bin2hex(random_bytes(4)));

    try {
        $seen = CommittedChild::run($cacheDir, function (): array {
            $key = SETTINGS_CACHE_COMMITTED_KEY;
            DB::table('setting_definitions')->insert([
                'key' => $key, 'group' => 'test', 'type' => 'int', 'default_value' => '5', 'min_value' => '1',
                'max_value' => '100', 'edit_permission' => 'settings.edit', 'takes_effect' => 'now', 'is_sensitive' => false,
                'description_en' => 'A committed cache test row.', 'scope_types' => '{global}',
            ]);
            $settings = app()->build(SettingsService::class);

            $first = $settings->int($key);
            DB::table('setting_definitions')->where('key', $key)->update(['default_value' => '9']);

            $values = [
                'first' => $first,
                'hit' => $settings->int($key),
                'hit_other_request' => app()->build(SettingsService::class)->int($key),
                'table' => $settings->fresh($key),
                'in_transaction' => DB::transactionLevel(),
            ];

            $settings->asSystem()->set($key, 7, SettingScope::global(), 'Committed cache test');

            return $values + [
                'after_write' => $settings->int($key),
                'after_write_other_request' => app()->build(SettingsService::class)->int($key),
            ];
        });

        expect($seen)->toBe([
            'first' => 5,
            'hit' => 5,
            'hit_other_request' => 5,
            'table' => 9,
            'in_transaction' => 0,
            'after_write' => 7,
            'after_write_other_request' => 7,
        ]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, [SETTINGS_CACHE_COMMITTED_KEY]);
    }

    expect(DB::table('setting_definitions')->where('key', SETTINGS_CACHE_COMMITTED_KEY)->exists())->toBeFalse();
});
