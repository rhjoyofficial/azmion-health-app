<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;
use App\Core\Files\Scan\ClamdScanner;
use App\Core\Files\Scan\ScannerUnavailable;
use App\Core\Files\Scan\ScanState;
use Tests\Support\FakeClamd;
use Tests\Support\UploadPictures;

/*
 * The service `scanner` in infra/local/compose.yaml with its limits, asked through our own client (plan-WP-25 decision 25). Everybody else tests
 * with FakeClamd. Without the container every test here is skipped and says so.
 *
 * To run it, with 7 GB of free memory, start the service in a project of its own and let the container of the tests into its network:
 *   docker compose -p <mine> -f infra/local/compose.yaml --profile scanner up -d --no-deps scanner
 *   docker network connect <mine>_scanner <container of the tests>
 * Tests that run beside Docker and not in it: SCANNER_TEST_HOST=<address of the container in that network>.
 */

beforeEach(function (): void {
    FakeClamd::ask(getenv('SCANNER_TEST_HOST') ?: 'scanner', 3310, 90);
    $this->scanner = app(ClamdScanner::class);
    try {
        $this->signatures = $this->scanner->signatures();
    } catch (ScannerUnavailable) {
        $this->markTestSkipped('NOT PROVEN HERE: no scanner answers. Start the service `scanner` and run this file again.');
    }
});

/** @param  iterable<string, string>  $files  name => content */
function scannerZip(iterable $files): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'sct-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** A PDF with these objects beside its empty page. @param list<string> $objects */
function scannerPdf(array $objects): string
{
    $all = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>', ...$objects];
    $pdf = "%PDF-1.7\n";
    $at = [];
    foreach ($all as $number => $object) {
        $at[] = strlen($pdf);
        $pdf .= ($number + 1)." 0 obj\n{$object}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= 'xref'."\n0 ".(count($all) + 1)."\n0000000000 65535 f \n".implode('', array_map(fn (int $from): string => sprintf("%010d 00000 n \n", $from), $at));

    return $pdf.'trailer << /Size '.(count($all) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

function scannerStream(string $content, string $dictionary = ''): string
{
    $packed = (string) gzcompress($content);

    return "<< {$dictionary} /Filter /FlateDecode /Length ".strlen($packed)." >>\nstream\n{$packed}\nendstream";
}

it('has signatures with a version and a date', function (): void {
    expect($this->signatures->version)->toMatch('~\A1\.5\.\d+/\d+\z~')->and($this->signatures->madeAt->year)->toBeGreaterThan(2025);
});

it('proves itself: EICAR found, a file with too many layers reported, a good one passed', function (): void {
    expect($this->scanner->isSound())->toBeTrue();
});

it('finds EICAR as it is, in a zip, and inside a PDF', function (string $file): void {
    $verdict = $this->scanner->scan([$file]);

    expect($verdict->state)->toBe(ScanState::Refused)->and($verdict->found)->toContain('Eicar');
})->with([
    'as it is' => fn (): string => UploadPictures::eicar(),
    'in a zip' => fn (): string => scannerZip(['letter.txt' => UploadPictures::eicar()]),
    'attached to a PDF' => fn (): string => scannerPdf(['<< /Type /Filespec /F (a.txt) /EF << /F 5 0 R >> >>', scannerStream(UploadPictures::eicar(), '/Type /EmbeddedFile')]),
]);

it('says so when a file goes past a limit, and never that it is clean', function (string $file, string $limit): void {
    $began = microtime(true);
    $verdict = $this->scanner->scan([$file]);

    expect([$verdict->state, $verdict->found])->toBe([ScanState::Unchecked, "Heuristics.Limits.Exceeded.{$limit}"])
        ->and(microtime(true) - $began)->toBeLessThan(80.0);
})->with([
    // The first two said "clean" while MaxFileSize was below MaxScanSize: clamd read the beginning and said nothing (2 January 2027).
    'one thing of 410 MB in a zip' => [fn (): string => scannerZip(['a' => str_repeat("\0", 410 * 1048576)]), 'MaxScanSize'],
    'the same as gzip' => [fn (): string => (string) gzencode(str_repeat("\0", 410 * 1048576)), 'MaxScanSize'],
    'three things of 150 MB in a zip' => [fn (): string => scannerZip(array_fill_keys(range('a', 'c'), str_repeat("\0", 150 * 1048576))), 'MaxScanSize'],
    'more than ten thousand things in a zip' => [fn (): string => scannerZip((function (): Generator {
        for ($number = 0; $number < 10_100; $number++) {
            yield "{$number}.txt" => "number {$number}";
        }
    })()), 'MaxFiles'],
    'a zip in a zip, twenty times' => [fn (): string => array_reduce(range(1, 20), fn (string $inner): string => scannerZip(['a.zip' => $inner]), 'x'), 'MaxRecursion'],
]);

it('finds EICAR behind the most layers that our own look at a PDF lets in, and that look refuses more', function (): void {
    $packed = fn (string $bytes, string $filters): string => scannerPdf(["<< /Filter [{$filters}] /Length ".strlen($bytes)." >>\nstream\n{$bytes}\nendstream"]);
    $twice = bin2hex((string) gzcompress(UploadPictures::eicar())).'>';
    $often = UploadPictures::eicar();
    for ($time = 0; $time < 1000; $time++) {
        $often = (string) gzcompress($often);
    }

    expect($this->scanner->scan([$packed($twice, '/ASCIIHexDecode /FlateDecode')])->state)->toBe(ScanState::Refused);
    // ClamAV gives up on so many layers and says "clean", so this one must never come as far.
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $packed($often, str_repeat('/FlateDecode ', 1000)));
    rewind($stream);
    expect(fn () => PdfActiveContent::check($stream))->toThrow(FileRefused::class);
});

it('reads an honest scan of twenty pages to the end', function (): void {
    $pages = array_map(static function (int $page): string {
        // A4 at 300 dpi in colour, lines of text on white: 26 MB for each page once it is unpacked.
        $line = str_repeat("\xFF", 1200).str_repeat("\x20\x20\x20", 2080).str_repeat("\xFF", 0);

        return scannerStream(str_repeat(str_repeat("\xFF", 7440).str_pad($line, 7440, chr($page + 1)), 1754), '/Type /XObject /Subtype /Image /Width 2480 /Height 3508 /ColorSpace /DeviceRGB /BitsPerComponent 8');
    }, range(1, 20));
    $began = microtime(true);
    $verdict = $this->scanner->scan([scannerPdf($pages)]);
    fwrite(STDERR, sprintf("\ntwenty pages: %s %s in %.1f s\n", $verdict->state->value, $verdict->found ?? '', microtime(true) - $began));

    expect($verdict->isClean)->toBeTrue();
});

it('gives no verdict about a file that is larger than it takes', function (): void {
    $piece = str_repeat('a', 1048576);

    expect(fn () => $this->scanner->scan((function () use ($piece): Generator {
        for ($megabyte = 0; $megabyte < 70; $megabyte++) {
            yield $piece;
        }
    })()))->toThrow(ScannerUnavailable::class);
});
