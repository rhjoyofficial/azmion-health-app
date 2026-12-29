<?php

declare(strict_types=1);

use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\CommittedChild;
use Tests\Support\SiteFixtures;

/*
 * The website pages through a cache that really stores (plan-WP-10 decision 7, brief point "address language wins and the
 * cache never mixes"). Inside the RefreshDatabase transaction VersionedCache reads through and stores nothing, so
 * SiteCacheTest cannot show this, whatever store it names. Here a forked child asks for the pages outside a transaction,
 * on the file store, each request with new request-scoped services: the settings and the brand come back whole from a
 * store that serialises, no language and no visitor's choice reaches another page through it, and a brand change is
 * there at the next load.
 */

it('serves each language its own page from a filled file cache, and a changed brand at the next load', function (): void {
    // cleanUp() removes the catalogue rows by key: only right while the committed table holds none.
    expect(DB::table('setting_definitions')->count())->toBe(0);

    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-site-committed-'.bin2hex(random_bytes(4)));

    try {
        $seen = CommittedChild::run($cacheDir, function () use ($cacheDir): array {
            SiteFixtures::boot();
            $body = function (string $address, array $cookies = []): string {
                app()->forgetScopedInstances();
                $this->unencryptedCookies = $cookies;
                $answer = $this->get($address);

                return $answer->getStatusCode().' '.$answer->headers->get('ETag').' '.$answer->getContent();
            };
            $files = fn (): int => is_dir($cacheDir) ? count(File::allFiles($cacheDir)) : 0;

            // What each page is when nothing was kept before it.
            File::deleteDirectory($cacheDir);
            $en = $body('/en');
            File::deleteDirectory($cacheDir);
            $bn = $body('/bn');

            $values = [
                'in_transaction' => DB::transactionLevel(),
                'stored' => $files() > 0,
                'ok' => [str_starts_with($bn, '200 "'), str_starts_with($en, '200 "')],
                'brand' => [str_contains($bn, '<html lang="bn"'), str_contains($en, '<html lang="en"')],
                'en_after_bn' => $body('/en') === $en,
                'bn_after_en' => $body('/bn') === $bn,
            ];

            $body('/bn', ['locale' => 'en', 'dorodi_low_data' => '1', 'dorodi_large_text' => '1', 'appearance' => 'dark']);
            $body('/en', ['locale' => 'bn', 'dorodi_low_data' => '1']);
            $body('/', ['locale' => 'en']);
            $values['after_other_visitors'] = [$body('/bn') === $bn, $body('/en') === $en];

            // And the other way round: the visitor who fills an empty cache made other choices than the next one.
            File::deleteDirectory($cacheDir);
            $other = $body('/bn', ['locale' => 'en', 'dorodi_low_data' => '1', 'dorodi_large_text' => '1', 'appearance' => 'dark']);
            $values['other_visitor_first'] = [str_contains($other, '<html lang="bn" class="dark large-text" data-low-data>'), str_contains($other, 'low_data&quot;:true') || str_contains($other, '"low_data":true'), $body('/bn') === $bn];
            $values['other_visitor_second'] = $body('/bn', ['dorodi_low_data' => '1']) !== $bn;
            $body('/en');

            DB::table('setting_definitions')->where('key', 'brand.name_en')->update(['default_value' => json_encode('Behind the cache')]);
            $values['hit'] = $body('/en') === $en;

            SiteFixtures::setting('brand.name_en', 'New name');
            $changed = $body('/en');

            return $values + ['after_change' => [$changed !== $en, str_contains($changed, 'New name'), str_contains($changed, 'Behind the cache')]];
        });

        expect($seen)->toBe([
            'in_transaction' => 0,
            'stored' => true,
            'ok' => [true, true],
            'brand' => [true, true],
            'en_after_bn' => true,
            'bn_after_en' => true,
            'after_other_visitors' => [true, true],
            'other_visitor_first' => [true, true, true],
            'other_visitor_second' => true,
            'hit' => true,
            'after_change' => [true, true, false],
        ]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, array_column(SettingDefinitionSeeder::catalogue(), 'key'));
    }

    expect(DB::table('setting_definitions')->count())->toBe(0);
});
