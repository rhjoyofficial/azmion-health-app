<?php

declare(strict_types=1);

use Tests\Architecture\Support\SourceScan;

/*
 * The one way in for a patient's file (plan-WP-18 decisions 6, 7 and 9). A second way would be a way around the redraw, the
 * funnel and the refusals, and a second writer of `pages/` keys would lose its files to the sweep.
 */

/** @return list<string> the files of $files whose code holds $word, relative to apps/server */
function vaultFilesNaming(array $files, string $word): array
{
    $root = str_replace('\\', '/', dirname(__DIR__, 2)).'/';
    $found = array_filter($files, fn (string $file): bool => str_contains((string) file_get_contents($file), $word));

    return array_values(array_map(fn (string $file): string => str_replace($root, '', str_replace('\\', '/', $file)), $found));
}

test('in the Vault only StoreUploadPage redraws pictures', function (): void {
    $vault = array_values(array_filter(SourceScan::appFiles(), fn (string $file): bool => str_contains(str_replace('\\', '/', $file), '/app/Modules/Vault/')));

    expect(vaultFilesNaming($vault, 'ImageReencoder'))->toBe(['app/Modules/Vault/Actions/Uploads/StoreUploadPage.php']);
});

test('only the two upload Actions store under the pages of a person', function (): void {
    $files = vaultFilesNaming(SourceScan::appFiles(), '::vaultPage(');
    sort($files);

    expect($files)->toBe(['app/Modules/Vault/Actions/Uploads/AddOriginalPdf.php', 'app/Modules/Vault/Actions/Uploads/StoreUploadPage.php']);
});
