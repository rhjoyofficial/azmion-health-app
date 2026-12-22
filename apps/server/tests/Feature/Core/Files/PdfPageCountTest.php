<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;
use App\Core\Files\PdfPageCount;

/*
 * PdfPageCount (plan-WP-11 decision 13, CR-22): how many pages an uploaded PDF has, read in the same pass that looks for
 * active content, so nothing unjudged is ever counted. Every file here is hostile input: what the pass cannot decide it
 * refuses. The number is never too small: it is the largest of the page objects in the file, the pages the page tree
 * reaches and the root's own /Count.
 */

const WP11K_CATALOG = '<< /Type /Catalog /Pages 2 0 R >>';

/**
 * A PDF with a correct classic xref table. Object 1 is the catalog.
 *
 * @param  array<int, string>  $objects  object number => its value
 */
function wp11k_pdf(array $objects): string
{
    $body = "%PDF-1.7\n";
    $offsets = [];
    foreach ($objects as $number => $value) {
        $offsets[$number] = strlen($body);
        $body .= "{$number} 0 obj\n{$value}\nendobj\n";
    }

    return $body.wp11k_xref($offsets, strlen($body));
}

/** @param  array<int, int>  $offsets  object number => offset */
function wp11k_xref(array $offsets, int $at, string $trailer = ''): string
{
    $xref = "xref\n0 1\n0000000000 65535 f \n";
    foreach ($offsets as $number => $offset) {
        $xref .= "{$number} 1\n".sprintf('%010d 00000 n ', $offset)."\n";
    }
    $size = max([1, ...array_keys($offsets)]) + 1;

    return $xref."trailer\n<< /Size {$size} /Root 1 0 R{$trailer} >>\nstartxref\n{$at}\n%%EOF\n";
}

/**
 * The same file saved once more: new versions of some objects after its end, with their own xref section.
 *
 * @param  array<int, string>  $objects
 */
function wp11k_update(string $pdf, array $objects): string
{
    preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $match);
    $offsets = [];
    foreach ($objects as $number => $value) {
        $offsets[$number] = strlen($pdf);
        $pdf .= "{$number} 0 obj\n{$value}\nendobj\n";
    }

    return $pdf.wp11k_xref($offsets, strlen($pdf), " /Prev {$match[1]}");
}

/**
 * A PDF 1.5 file: $plain objects as they are, $packed objects inside one compressed object stream, all listed by an
 * xref stream.
 *
 * @param  array<int, string>  $plain
 * @param  array<int, string>  $packed
 */
function wp11k_packed(array $plain, array $packed): string
{
    [$header, $values] = ['', ''];
    foreach ($packed as $number => $value) {
        $header .= "{$number} ".strlen($values).' ';
        $values .= $value."\n";
    }
    $stream = max([...array_keys($plain), ...array_keys($packed)]) + 1;
    $plain[$stream] = wp11k_stream($header.$values, '/Type /ObjStm /N '.count($packed).' /First '.strlen($header));

    $body = "%PDF-1.7\n";
    $rows = [];
    foreach ($plain as $number => $value) {
        $rows[$number] = [1, strlen($body), 0];
        $body .= "{$number} 0 obj\n{$value}\nendobj\n";
    }
    foreach (array_keys($packed) as $index => $number) {
        $rows[$number] = [2, $stream, $index];
    }
    $at = strlen($body);
    $rows[$stream + 1] = [1, $at, 0];
    ksort($rows);
    [$index, $data] = ['', ''];
    foreach ($rows as $number => [$kind, $two, $three]) {
        $index .= "{$number} 1 ";
        $data .= chr($kind).pack('N', $two).pack('n', $three);
    }
    $size = $stream + 2;

    return $body.($stream + 1)." 0 obj\n<< /Type /XRef /Size {$size} /Index [{$index}] /W [1 4 2] /Root 1 0 R /Length ".strlen($data)
        ." >>\nstream\n{$data}\nendstream\nendobj\nstartxref\n{$at}\n%%EOF\n";
}

function wp11k_stream(string $data, string $dictionary = ''): string
{
    $data = (string) gzcompress($data);

    return "<< {$dictionary} /Filter /FlateDecode /Length ".strlen($data)." >>\nstream\n{$data}\nendstream";
}

/** @return array<int, string> a catalog, a flat page tree and $pages pages (from object 3), each with its content */
function wp11k_pages(int $pages, ?string $count = null, string $catalog = WP11K_CATALOG): array
{
    $objects = [1 => $catalog, 2 => ''];
    $kids = '';
    for ($i = 0; $i < $pages; $i++) {
        [$page, $content] = [3 + 2 * $i, 4 + 2 * $i];
        $kids .= "{$page} 0 R ";
        $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents {$content} 0 R >>";
        $objects[$content] = wp11k_stream("BT /F1 12 Tf 72 720 Td (page {$i}) Tj ET");
    }
    $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count ".($count ?? $pages).' >>';

    return $objects;
}

/** @return resource */
function wp11k_open(string $pdf)
{
    $stream = fopen('php://temp', 'w+b');
    assert($stream !== false);
    fwrite($stream, $pdf);
    rewind($stream);

    return $stream;
}

/** The number of pages, or the reason of the refusal. */
function wp11k_count(string $pdf): int|string
{
    try {
        return PdfPageCount::of(wp11k_open($pdf));
    } catch (FileRefused $refused) {
        return $refused->reason;
    }
}

function wp11k_check(string $pdf): ?string
{
    return PdfActiveContent::check(wp11k_open($pdf))?->reason;
}

it('counts the pages of an honest file', function (string $pdf, int $pages): void {
    expect(wp11k_check($pdf))->toBeNull()
        ->and(wp11k_count($pdf))->toBe($pages);
})->with([
    'one page' => fn (): array => [wp11k_pdf(wp11k_pages(1)), 1],
    'thirty pages' => fn (): array => [wp11k_pdf(wp11k_pages(30)), 30],
    'one page over a cap of thirty' => fn (): array => [wp11k_pdf(wp11k_pages(31)), 31],
    'a nested page tree' => fn (): array => [wp11k_pdf([
        1 => WP11K_CATALOG,
        2 => '<< /Type /Pages /Kids [3 0 R 4 0 R 8 0 R] /Count 4 >>',
        3 => '<< /Type /Pages /Parent 2 0 R /Kids [5 0 R] /Count 1 >>',
        4 => '<< /Type /Pages /Parent 2 0 R /Kids [6 0 R 7 0 R] /Count 2 >>',
        5 => '<< /Type /Page /Parent 3 0 R >>',
        6 => '<< /Type /Page /Parent 4 0 R >>',
        7 => '<< /Type /Page /Parent 4 0 R >>',
        8 => '<< /Type /Page /Parent 2 0 R >>',
    ]), 4],
    'the page tree and its pages inside an object stream' => fn (): array => [wp11k_packed(
        [1 => WP11K_CATALOG],
        [2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>', 3 => '<< /Type /Page /Parent 2 0 R >>', 4 => '<< /Type /Page /Parent 2 0 R >>'],
    ), 2],
    'the catalog inside the object stream too' => fn (): array => [wp11k_packed(
        [4 => '<< /Type /Page /Parent 2 0 R >>'],
        [1 => WP11K_CATALOG, 2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>', 3 => '<< /Type /Page /Parent 2 0 R >>'],
    ), 2],
    'names written with hex escapes' => fn (): array => [wp11k_pdf([
        1 => WP11K_CATALOG,
        2 => '<< /Type /Pages /K#69ds [3 0 R] /Co#75nt 1 >>',
        3 => '<< /Typ#65 /P#61ge /Parent 2 0 R >>',
    ]), 1],
    'the words /Type /Page in a string, a comment and page text are not pages' => fn (): array => [wp11k_pdf([
        1 => WP11K_CATALOG,
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Note (<< /Type /Page >>) >> % << /Type /Page >>',
        4 => wp11k_stream('BT (<< /Type /Page >>) Tj ET /Type /Page'),
        5 => '<< /Holder << /Type /Page >> /List [ << /Type /Page >> ] >>',
    ]), 1],
]);

it('counts a file that was changed and saved again: a page written anew is still one page, an added one counts', function (): void {
    $first = wp11k_pdf(wp11k_pages(2));
    $rewritten = wp11k_update($first, [3 => '<< /Type /Page /Parent 2 0 R /Rotate 90 >>']);
    $added = wp11k_update($rewritten, [
        2 => '<< /Type /Pages /Kids [3 0 R 5 0 R 9 0 R] /Count 3 >>',
        9 => '<< /Type /Page /Parent 2 0 R >>',
    ]);

    expect(wp11k_count($first))->toBe(2)
        ->and(wp11k_count($rewritten))->toBe(2)
        ->and(wp11k_count($added))->toBe(3);
});

describe('a file that lies about its pages is counted at the larger number', function (): void {
    it('takes the page objects when /Count is smaller', function (string $pdf): void {
        expect(wp11k_count($pdf))->toBe(40);
    })->with([
        '/Count 1 over 40 pages' => fn (): string => wp11k_pdf(wp11k_pages(40, '1')),
        '/Count 0 over 40 pages' => fn (): string => wp11k_pdf(wp11k_pages(40, '0')),
        '40 pages the page tree does not name' => fn (): string => wp11k_pdf(array_replace(
            wp11k_pages(40), [2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>'],
        )),
        'the later save names one page, the 40 are still in the file' => fn (): string => wp11k_update(
            wp11k_pdf(wp11k_pages(40)), [2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>'],
        ),
        '40 pages hidden in an object stream' => fn (): string => wp11k_packed(
            [1 => WP11K_CATALOG, 2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>'],
            array_fill(3, 40, '<< /Type /Page /Parent 2 0 R >>'),
        ),
    ]);

    it('takes /Count when the page objects are fewer', function (string $count, int $pages): void {
        expect(wp11k_count(wp11k_pdf(wp11k_pages(1, $count))))->toBe($pages);
    })->with([['40', 40], ['99999999999999999999999', PHP_INT_MAX]]);

    it('takes what the page tree reaches: a page named many times, and pages that do not say they are pages', function (string $pdf): void {
        expect(wp11k_count($pdf))->toBe(40);
    })->with([
        'one page object named 40 times' => fn (): string => wp11k_pdf([
            1 => WP11K_CATALOG,
            2 => '<< /Type /Pages /Kids ['.str_repeat('3 0 R ', 40).'] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R >>',
        ]),
        '40 pages with no /Type' => fn (): string => wp11k_pdf([
            1 => WP11K_CATALOG,
            2 => '<< /Type /Pages /Kids ['.implode(' ', array_map(fn (int $n): string => "{$n} 0 R", range(3, 42))).'] /Count 1 >>',
        ] + array_fill(3, 40, '<< /Parent 2 0 R /MediaBox [0 0 595 842] >>')),
        '40 pages whose /Type is somewhere else' => fn (): string => wp11k_pdf([
            1 => WP11K_CATALOG,
            2 => '<< /Type /Pages /Kids ['.implode(' ', array_map(fn (int $n): string => "{$n} 0 R", range(3, 42))).'] /Count 1 >>',
        ] + array_fill(3, 40, '<< /Type 50 0 R /Parent 2 0 R >>') + [50 => '/Page']),
    ]);
});

describe('what the count cannot decide is refused', function (): void {
    it('refuses a root /Count that is not one plain whole number', function (string $entry): void {
        $pdf = wp11k_pdf([
            1 => WP11K_CATALOG,
            2 => "<< /Type /Pages /Kids [3 0 R] {$entry} >>",
            3 => '<< /Type /Page /Parent 2 0 R >>',
            4 => '1',
        ]);

        expect(wp11k_check($pdf))->toBeNull()
            ->and(wp11k_count($pdf))->toBe('pdf_unreadable');
    })->with([
        'missing' => '',
        'indirect' => '/Count 4 0 R',
        'negative' => '/Count -1',
        'with a sign' => '/Count +1',
        'not whole' => '/Count 1.0',
        'a name' => '/Count /One',
        'a text' => '/Count (1)',
        'a list' => '/Count [1]',
        'given twice' => '/Count 1 /Count 40',
    ]);

    it('refuses a page tree it cannot follow', function (array $objects): void {
        $pdf = wp11k_pdf([1 => WP11K_CATALOG] + $objects);

        expect(wp11k_check($pdf))->toBeNull()
            ->and(wp11k_count($pdf))->toBe('pdf_unreadable');
    })->with([
        'no page at all' => [[2 => '<< /Type /Pages /Kids [] /Count 0 >>']],
        'a root with no /Kids' => [[2 => '<< /Type /Pages /Count 1 >>', 3 => '<< /Type /Page >>']],
        'a root that is no dictionary' => [[2 => '[3 0 R]', 3 => '<< /Type /Page >>']],
        '/Kids by reference' => [[2 => '<< /Type /Pages /Kids 4 0 R /Count 1 >>', 3 => '<< /Type /Page >>', 4 => '[3 0 R]']],
        '/Kids that holds more than references' => [[2 => '<< /Type /Pages /Kids [3 0 R << /Type /Page >>] /Count 1 >>', 3 => '<< /Type /Page >>']],
        'a page that is no object of the file' => [[2 => '<< /Type /Pages /Kids [3 0 R 9 0 R] /Count 1 >>', 3 => '<< /Type /Page >>']],
        'a page that is only a pointer to a page' => [[2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', 3 => '4 0 R', 4 => '<< /Kids [5 0 R] >>', 5 => '<< /A 1 >>']],
        'a tree that is its own child' => [[2 => '<< /Type /Pages /Kids [3 0 R 2 0 R] /Count 1 >>', 3 => '<< /Type /Page >>']],
        'two nodes that hold each other' => [[2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', 3 => '<< /Kids [4 0 R] >>', 4 => '<< /Kids [3 0 R] >>']],
        'one node hung in two places' => [[2 => '<< /Type /Pages /Kids [3 0 R 3 0 R] /Count 1 >>', 3 => '<< /Kids [4 0 R] >>', 4 => '<< /Type /Page >>']],
    ]);

    it('refuses a file that lists its page tree in two places at once: readers differ on which one counts', function (int $number, string $other): void {
        // The other version hangs 40 pages in the tree that do not say they are pages; one xref section lists both.
        $objects = [
            1 => WP11K_CATALOG,
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R >>',
            4 => '<< /Type /Pages /Kids ['.implode(' ', array_map(fn (int $n): string => "{$n} 0 R", range(5, 44))).'] /Count 1 >>',
        ] + array_fill(5, 40, '<< /Parent 4 0 R >>');
        $body = "%PDF-1.7\n";
        $rows = '';
        foreach ([...array_map(null, array_keys($objects), $objects), [$number, $other]] as [$n, $value]) {
            $rows .= "{$n} 1\n".sprintf('%010d 00000 n ', strlen($body))."\n";
            $body .= "{$n} 0 obj\n{$value}\nendobj\n";
        }
        $pdf = $body."xref\n{$rows}trailer\n<< /Size 45 /Root 1 0 R >>\nstartxref\n".strlen($body)."\n%%EOF\n";

        expect(wp11k_check($pdf))->toBeNull()
            ->and(wp11k_count($pdf))->toBe('pdf_unreadable');
    })->with([
        'two catalogs' => [1, '<< /Type /Catalog /Pages 4 0 R >>'],
        'two roots of the tree' => [2, '<< /Type /Pages /Kids [4 0 R] /Count 1 >>'],
        'two versions of one page' => [3, '<< /Kids [4 0 R] >>'],
    ]);

    it('refuses a page bomb at once: ten levels that each name the next ten times', function (): void {
        $objects = [1 => WP11K_CATALOG];
        for ($n = 2; $n < 12; $n++) {
            $objects[$n] = '<< /Type /Pages /Kids ['.str_repeat(($n + 1).' 0 R ', 10).'] /Count 1 >>';
        }
        $objects[12] = '<< /Type /Page >>';
        $started = hrtime(true);

        expect(wp11k_count(wp11k_pdf($objects)))->toBe('pdf_unreadable')
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(5.0);
    });

    it('refuses a file cut off anywhere, and never counts one', function (): void {
        $pdf = wp11k_pdf(wp11k_pages(1));
        $end = strrpos($pdf, "\n%%EOF");
        expect(wp11k_count(substr($pdf, 0, (int) $end)))->toBe(1);

        $counted = [];
        for ($bytes = 0; $bytes < $end; $bytes++) {
            if (wp11k_count(substr($pdf, 0, $bytes)) !== 'pdf_unreadable') {
                $counted[] = $bytes;
            }
        }
        expect($counted)->toBe([]);
    });

    it('refuses what is no PDF', function (string $bytes): void {
        expect(wp11k_count($bytes))->toBe('pdf_unreadable');
    })->with(['empty' => '', 'text' => 'hello', 'only the first line' => "%PDF-1.7\n", 'noise' => fn (): string => "%PDF-1.7\n".implode('', array_map(fn (int $i): string => hash('sha512', (string) $i, true), range(1, 64)))]);
});

describe('the refusals of the active content check come first, before any count', function (): void {
    it('refuses an encrypted file as encrypted, whatever its page tree says', function (): void {
        $objects = wp11k_pages(1, '-1');
        $pdf = str_replace('/Root 1 0 R', '/Root 1 0 R /Encrypt 9 0 R', wp11k_pdf($objects));
        $escaped = str_replace('/Root 1 0 R', '/Root 1 0 R /Encr#79pt 9 0 R', wp11k_pdf($objects));

        expect(wp11k_count($pdf))->toBe('pdf_encrypted')
            ->and(wp11k_count($escaped))->toBe('pdf_encrypted');
    });

    it('refuses active content as active, in plain objects and hidden in an object stream', function (string $value): void {
        // The page tree is broken on purpose: the answer is still the active content.
        $broken = '<< /Type /Pages /Kids [3 0 R] /Count -1 >>';
        $plain = wp11k_pdf([1 => WP11K_CATALOG, 2 => $broken, 3 => '<< /Type /Page /Parent 2 0 R >>', 4 => $value]);
        $hidden = wp11k_packed([1 => WP11K_CATALOG, 2 => $broken, 3 => '<< /Type /Page /Parent 2 0 R >>'], [4 => $value]);

        expect(wp11k_count($plain))->toBe('active_content')
            ->and(wp11k_count($hidden))->toBe('active_content');
    })->with([
        'JavaScript' => '<< /S /JavaScript /JS (app.alert) >>',
        'JavaScript with hex escapes' => '<< /S /J#61vaScript /#4AS (app.alert) >>',
        'an embedded file' => '<< /Type /Filespec /F (a.exe) /EF << /F 3 0 R >> >>',
        'an embedded file with hex escapes' => '<< /Names << /Embedded#46iles 3 0 R >> >>',
        'a launch action' => '<< /S /Launch /F (cmd.exe) >>',
        'a launch action with hex escapes' => '<< /S /#4caunch /F (cmd.exe) >>',
        'an XFA form' => '<< /XFA 3 0 R >>',
        'rich media' => '<< /Subtype /RichMedia >>',
        'an open action' => '<< /Type /Catalog /Pages 2 0 R /OpenAction << /S /GoTo /D [3 0 R /Fit] >> >>',
        'an open action with hex escapes' => '<< /Open#41ction 3 0 R >>',
    ]);

    it('refuses an open action that check() lets through: the public answer of check() stays as it is', function (string $action): void {
        $pdf = wp11k_pdf(wp11k_pages(1, catalog: "<< /Type /Catalog /Pages 2 0 R /OpenAction {$action} >>"));

        expect(wp11k_check($pdf))->toBeNull()
            ->and(wp11k_count($pdf))->toBe('active_content');
    })->with([
        'a web link' => '<< /S /URI /URI (https://lab.example/report) >>',
        'a jump to a page' => '<< /S /GoTo /D [3 0 R /Fit] >>',
        'a place to open at' => '[3 0 R /Fit]',
        'something kept elsewhere' => '4 0 R',
    ]);
});

describe('a file made to eat the server stays inside its bounds', function (): void {
    /** Runs the count and gives [answer, seconds, peak megabytes above the start]. */
    $measure = function (string $pdf): array {
        $stream = wp11k_open($pdf);
        unset($pdf);
        memory_reset_peak_usage();
        [$memory, $started] = [memory_get_usage(), hrtime(true)];
        try {
            $answer = PdfPageCount::of($stream);
        } catch (FileRefused $refused) {
            $answer = $refused->reason;
        }

        return [$answer, (hrtime(true) - $started) / 1e9, (memory_get_peak_usage() - $memory) / 1048576];
    };

    it('stops a decompression bomb at the cap', function (string $dictionary) use ($measure): void {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        assert($deflate !== false);
        $data = '';
        for ($i = 0; $i < 200; $i++) {
            $data .= deflate_add($deflate, str_repeat(' ', 1048576), ZLIB_NO_FLUSH);
        }
        $data .= deflate_add($deflate, '', ZLIB_FINISH);
        $objects = wp11k_pages(1);
        $objects[4] = "<< {$dictionary} /Filter /FlateDecode /Length ".strlen($data)." >>\nstream\n{$data}\nendstream";

        [$answer, $seconds, $megabytes] = $measure(wp11k_pdf($objects));

        expect($answer)->toBe('pdf_unreadable')
            ->and($seconds)->toBeLessThan(20.0)
            ->and($megabytes)->toBeLessThan(96.0);
    })->with(['page content' => '', 'an object stream' => '/Type /ObjStm /N 1 /First 4']);

    it('stops a flood of tokens at the budget', function () use ($measure): void {
        $objects = wp11k_pages(1);
        for ($n = 5; $n < 260; $n++) {
            $objects[$n] = '['.str_repeat('0 ', 9_900).']';
        }

        [$answer, $seconds, $megabytes] = $measure(wp11k_pdf($objects));

        expect($answer)->toBe('pdf_unreadable')
            ->and($seconds)->toBeLessThan(30.0)
            ->and($megabytes)->toBeLessThan(96.0);
    });

    it('counts a hundred thousand tiny pages in bounded time and memory', function () use ($measure): void {
        $objects = [1 => WP11K_CATALOG, 2 => ''];
        $nodes = '';
        for ($node = 0; $node < 40; $node++) {
            $at = 3 + $node * 2_501;
            $nodes .= "{$at} 0 R ";
            $kids = '';
            for ($i = 1; $i <= 2_500; $i++) {
                $kids .= ($at + $i).' 0 R ';
                $objects[$at + $i] = '<</Type/Page>>';
            }
            $objects[$at] = "<< /Kids [{$kids}] >>";
        }
        $objects[2] = "<< /Kids [{$nodes}] /Count 1 >>";

        [$answer, $seconds, $megabytes] = $measure(wp11k_pdf($objects));

        expect($answer)->toBe(100_000)
            ->and($seconds)->toBeLessThan(30.0)
            ->and($megabytes)->toBeLessThan(160.0);
    });
});
