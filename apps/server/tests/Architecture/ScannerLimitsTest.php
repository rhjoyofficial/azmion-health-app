<?php

declare(strict_types=1);

use App\Core\Files\PdfActiveContent;

/*
 * The limits of the scanner (infra/local/scanner/clamd.conf) against what our app lets in and waits for (plan-WP-25 decision 25). Tried against
 * the real one in ScannerContainerTest, which needs its container; this one always runs.
 */

/** @return array<string, string> */
function scannerLimits(): array
{
    $file = dirname(__DIR__, 4).'/infra/local/scanner/clamd.conf';
    expect(is_file($file))->toBeTrue("{$file} is not there: compose.yaml mounts it for the tests");
    preg_match_all('~^([A-Z]\w+) (.+)$~m', (string) file_get_contents($file), $lines);

    return array_combine($lines[1], $lines[2]);
}

test('what goes past a limit is reported, and every limit is written out', function (): void {
    $limits = scannerLimits();

    expect($limits['AlertExceedsMax'] ?? 'no')->toBe('yes')
        ->and(array_diff(['MaxScanSize', 'MaxFileSize', 'MaxRecursion', 'MaxFiles', 'MaxScanTime', 'StreamMaxLength'], array_keys($limits)))->toBe([])
        // Below MaxScanSize, clamd reads the beginning of one large thing in a file and says "clean" without a word about the rest.
        ->and($limits['MaxFileSize'])->toBe($limits['MaxScanSize'])
        // isSound() shows a file with thirty layers.
        ->and((int) $limits['MaxRecursion'])->toBeBetween(5, 29);
});

test('the largest upload fits, and the scanner gives up before our client does', function (): void {
    $limits = scannerLimits();
    preg_match("~'answer_seconds' => (\\d+)~", (string) file_get_contents(dirname(__DIR__, 2).'/config/core.php'), $waits);
    $largest = max(array_map(fn (string $key): int => (int) collect(require dirname(__DIR__, 2).'/database/data/settings-catalogue.php')->firstWhere('key', $key)['max'],
        ['vault.pdf_original_max_mb', 'doctors.document_max_mb', 'intake.voice_note.max_mb']));

    expect((int) $limits['StreamMaxLength'])->toBeGreaterThan($largest)
        ->and((int) $limits['MaxScanSize'] * 1048576)->toBeGreaterThan(2 * PdfActiveContent::TOTAL_CAP_BYTES)
        ->and((int) $limits['MaxScanTime'])->toBeLessThan((int) $waits[1] * 1000);
});
