<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\TransactionSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\CommittedChild;

/*
 * readAhead() with real commits and two connections (speed package; plan-WP-09 decision 5b stays): what a transaction named is not
 * seen by another connection, is not in the next transaction, never comes from the shared cache and never goes into it.
 */

const READ_AHEAD_COMMITTED_KEY = 'test.read_ahead_committed';

it('remembers for one transaction of one connection, past the shared cache', function (): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-read-ahead-'.bin2hex(random_bytes(4)));

    try {
        $seen = CommittedChild::run($cacheDir, function () use ($cacheDir): array {
            $key = READ_AHEAD_COMMITTED_KEY;
            $files = fn (): int => File::exists($cacheDir) ? count(File::allFiles($cacheDir)) : 0;
            $asked = function (Closure $work): int {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $work();

                return count(DB::getQueryLog());
            };
            DB::table('setting_definitions')->insert([
                'key' => $key, 'group' => 'test', 'type' => 'int', 'default_value' => '5', 'min_value' => '1', 'max_value' => '100', 'edit_permission' => 'settings.edit',
                'takes_effect' => 'now', 'is_sensitive' => false, 'description_en' => 'A committed test row.', 'scope_types' => '{global}',
            ]);
            $settings = app()->build(SettingsService::class);
            $values = ['outside_asked' => $asked(fn () => $settings->readAhead([$key])), 'outside_files' => $files()];

            // The office, on a connection of its own and with a memory of its own: in life it is another process.
            config(['database.connections.office' => config('database.connections.'.CommittedChild::CONNECTION)]);
            $elsewhere = app()->build(TransactionSettings::class);
            $office = function (Closure $work) use ($elsewhere): mixed {
                DB::setDefaultConnection('office');
                try {
                    return $work(app()->makeWith(SettingsService::class, ['ahead' => $elsewhere]));
                } finally {
                    DB::setDefaultConnection(CommittedChild::CONNECTION);
                }
            };

            DB::transaction(function () use ($settings, $key, $office, $files, $asked, &$values): void {
                $settings->readAhead([$key]);
                $values['named'] = $settings->int($key);
                // Two connections in a transaction at one moment, even with one memory: what one named the other does not see.
                DB::setDefaultConnection('office');
                $values['office_asked'] = DB::transaction(fn (): int => $asked(fn () => $settings->int($key)));
                DB::setDefaultConnection(CommittedChild::CONNECTION);
                $office(fn (SettingsService $theirs) => $theirs->asSystem()->set($key, 7, SettingScope::global(), 'Saved by the office'));
                $values += ['still_named' => $settings->int($key), 'fresh' => $settings->fresh($key), 'inside_files' => $files()];
            });
            DB::transaction(function () use ($settings, $key, &$values): void {
                $values['next_transaction'] = $settings->int($key);
            });
            $values['after'] = $settings->int($key);
            $values['cached'] = $files() > 0;

            return $values;
        });

        expect($seen)->toBe([
            'outside_asked' => 0, 'outside_files' => 0, 'named' => 5, 'office_asked' => 1, 'still_named' => 5, 'fresh' => 7, 'inside_files' => $seen['inside_files'],
            'next_transaction' => 7, 'after' => 7, 'cached' => true,
        ])
            // The office's save writes its new cache token, and nothing else does.
            ->and($seen['inside_files'])->toBeLessThanOrEqual(1);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, [READ_AHEAD_COMMITTED_KEY]);
    }
});
