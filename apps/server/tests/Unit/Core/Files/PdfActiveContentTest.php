<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;
use Tests\Support\HostilePdf;

/** @return resource */
function pdfBytesStream(string $bytes)
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

/** The catalog (object 1, at offset 9 right after the header) and its empty page tree (object 2). */
const PDF_CATALOG = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";

const PDF_PAGES = "2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n";

/** Offset of PDF_PAGES in a file that starts "%PDF-1.7\n".PDF_CATALOG.PDF_PAGES. */
function pdfPagesAt(): int
{
    return 9 + strlen(PDF_CATALOG);
}

/**
 * A small PDF with a correct classic xref table: a catalog object and its page tree, then the given objects (each
 * starts "N 0 obj"). $adjust may change the offsets written into the table (object number => offset) before they
 * are written.
 *
 * @param  list<string>  $objects
 * @param  (Closure(string, array<int, int>): array<int, int>)|null  $adjust
 */
function pdfBuild(array $objects, ?Closure $adjust = null, string $trailerExtra = '',
    string $catalog = '<< /Type /Catalog /Pages 2 0 R >>', string $pages = '<< /Type /Pages /Kids [] /Count 0 >>'): string
{
    $body = "%PDF-1.7\n";
    $offsets = [];
    foreach (["1 0 obj\n{$catalog}\nendobj\n", "2 0 obj\n{$pages}\nendobj\n", ...$objects] as $object) {
        preg_match('/^(\d+) 0 obj/', $object, $match);
        $offsets[(int) $match[1]] = strlen($body);
        $body .= $object;
    }
    if ($adjust !== null) {
        $offsets = $adjust($body, $offsets);
    }

    return $body.pdfXrefSection($offsets, strlen($body), $trailerExtra);
}

/** @param array<int, int> $offsets object number => offset */
function pdfXrefSection(array $offsets, int $at, string $trailerExtra = ''): string
{
    ksort($offsets);
    $xref = "xref\n0 1\n0000000000 65535 f \n";
    foreach ($offsets as $number => $offset) {
        $xref .= "{$number} 1\n".sprintf('%010d 00000 n ', $offset)."\n";
    }
    $size = max(array_keys($offsets)) + 1;

    return $xref."trailer\n<< /Size {$size} /Root 1 0 R{$trailerExtra} >>\nstartxref\n{$at}\n%%EOF\n";
}

function pdfWith(string ...$objects): string
{
    return pdfBuild($objects);
}

function pdfStreamObject(int $number, string $dict, string $data): string
{
    return "{$number} 0 obj\n<< {$dict} /Length ".strlen($data)." >>\nstream\n{$data}\nendstream\nendobj\n";
}

/**
 * A PDF whose objects 4 (object stream holding object 5) and 6 (the xref stream itself) are listed by an xref
 * stream with /W [1 4 2]. $rows overrides entries by object number: [type, field 2, field 3]. $extra objects
 * (numbered 7 and up, in order) go before the xref stream and are listed in it.
 *
 * @param  array<int, array{int, int, int}>  $rows
 * @param  array<int, string>  $extra
 */
function pdfWithXrefStream(array $rows = [], string $extraDict = '', int $predictor = 12, array $extra = [],
    string $object5 = '<< /Type /Font /BaseFont /Helvetica >>', ?string $objStm = null, string $objStmCounts = '/N 1 /First 4',
    string $catalog = PDF_CATALOG): string
{
    $body = "%PDF-1.7\n";
    $offsets = [];
    $objStm = (string) gzcompress($objStm ?? "5 0 {$object5}");
    foreach ([
        1 => $catalog,
        2 => PDF_PAGES,
        4 => pdfStreamObject(4, "/Type /ObjStm {$objStmCounts} /Filter /FlateDecode", $objStm),
    ] + $extra as $number => $object) {
        $offsets[$number] = strlen($body);
        $body .= $object;
    }
    $offsets[6] = strlen($body);

    $table = [0 => [0, 0, 65535], 1 => [1, $offsets[1], 0], 2 => [1, $offsets[2], 0], 3 => [0, 0, 0], 4 => [1, $offsets[4], 0],
        5 => [2, 4, 0], 6 => [1, $offsets[6], 0]];
    foreach (array_keys($extra) as $number) {
        $table[$number] = [1, $offsets[$number], 0];
    }
    foreach ($rows as $number => $row) {
        $table[$number] = $row;
    }
    $size = count($table);

    $raw = '';
    $previous = str_repeat("\0", 7);
    foreach ($table as [$type, $two, $three]) {
        $row = chr($type).pack('N', $two).pack('n', $three);
        if ($predictor === 12) {
            // PNG "Up": each byte minus the byte above it.
            $encoded = '';
            for ($i = 0; $i < 7; $i++) {
                $encoded .= chr((ord($row[$i]) - ord($previous[$i])) & 0xFF);
            }
            $raw .= "\x02".$encoded;
        } else {
            $raw .= $row;
        }
        $previous = $row;
    }
    $parms = match ($predictor) {
        12 => ' /DecodeParms << /Columns 7 /Predictor 12 >>',
        1 => '',
        default => " /DecodeParms << /Columns 7 /Predictor {$predictor} >>",
    };
    $data = (string) gzcompress($raw);
    $body .= pdfStreamObject(6, "/Type /XRef /Size {$size} /W [1 4 2] /Root 1 0 R /Filter /FlateDecode{$parms}{$extraDict}", $data);

    return $body."startxref\n{$offsets[6]}\n%%EOF\n";
}

/** zlib data that inflates to $megabytes MB of zeros, made without holding the plain bytes in memory. */
function zeroBomb(int $megabytes): string
{
    $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
    $out = '';
    $mb = str_repeat("\0", 1048576);
    for ($i = 0; $i < $megabytes; $i++) {
        $out .= deflate_add($deflate, $mb, ZLIB_NO_FLUSH);
    }

    return $out.deflate_add($deflate, '', ZLIB_FINISH);
}

function pdfCheck(string $pdf): ?string
{
    return PdfActiveContent::check(pdfBytesStream($pdf))?->reason;
}

const PDF_LENGTH_DATA = 'BT /F1 12 Tf 72 712 Td (scanned page) Tj ET';

function pdfLengthStream(int $number, string $length, string $data = PDF_LENGTH_DATA, string $dict = ''): string
{
    return "{$number} 0 obj\n<< {$dict}/Length {$length} >>\nstream\n{$data}\nendstream\nendobj\n";
}

function pdfLengthObject(int $number, string $value): string
{
    return "{$number} 0 obj\n{$value}\nendobj\n";
}

/** @return list<string> streams whose lengths are separate objects written after them, as CamScanner does */
function pdfLengthsCamScanner(): array
{
    $image = HostilePdf::jpeg(10, 10)."\xFF\xD9".random_bytes(500);

    return [
        pdfLengthStream(4, '6 0 R'), pdfLengthObject(6, (string) strlen(PDF_LENGTH_DATA)),
        pdfLengthStream(5, '7 0 R', $image, '/Type /XObject /Subtype /Image /Width 10 /Height 10 /Filter /DCTDecode '),
        pdfLengthObject(7, (string) strlen($image)),
        pdfLengthStream(8, '9 0 R', (string) gzcompress(PDF_LENGTH_DATA), '/Filter /FlateDecode '),
        pdfLengthObject(9, (string) strlen((string) gzcompress(PDF_LENGTH_DATA))),
    ];
}

/**
 * An xref stream object (unfiltered, /W [1 4 2]) listing $table: object number => [type, field 2, field 3].
 *
 * @param  array<int, array{int, int, int}>  $table
 */
function pdfXrefStreamObject(int $number, array $table, string $extraDict = ''): string
{
    ksort($table);
    [$index, $raw] = ['', ''];
    foreach ($table as $listed => [$type, $two, $three]) {
        $index .= "{$listed} 1 ";
        $raw .= chr($type).pack('N', $two).pack('n', $three);
    }
    $size = max(array_keys($table)) + 1;

    return pdfStreamObject($number, "/Type /XRef /Size {$size} /Index [{$index}] /W [1 4 2]{$extraDict}", $raw);
}

/**
 * A file whose only xref is a compressed xref stream of $rows rows of $width bytes: all free, except that 7-byte
 * rows list the catalog (object 1, at offset 9) and its page tree (object 2) so /Root resolves.
 */
function pdfFreeRowsXref(string $dict, int $rows, int $width): string
{
    $body = "%PDF-1.7\n".PDF_CATALOG.PDF_PAGES;
    $at = strlen($body);
    $data = str_repeat("\0", $width * $rows);
    if ($width === 7 && $rows > 2) {
        $data = substr_replace($data, "\x01".pack('N', 9)."\0\0\x01".pack('N', pdfPagesAt())."\0\0", 7, 14);
    }
    $body .= pdfStreamObject(6, "/Type /XRef {$dict} /Root 1 0 R /Filter /FlateDecode", (string) gzcompress($data));

    return $body."startxref\n{$at}\n%%EOF\n";
}

/**
 * Object 4 is an object stream holding object 5, listed by xref stream 6; then an update section, xref stream 7
 * with /Prev, lists object 4 as $newest. $older overrides object 4's entry in the first section.
 *
 * @param  array{int, int, int}|null  $older
 * @param  array{int, int, int}|null  $newest  null: list object 4 at its real offset
 */
function pdfObjectStreamUpdate(?array $older = null, ?array $newest = null): string
{
    $body = "%PDF-1.7\n".PDF_CATALOG.PDF_PAGES;
    $offsets = [1 => 9, 2 => pdfPagesAt()];
    $offsets[4] = strlen($body);
    $body .= pdfStreamObject(4, '/Type /ObjStm /N 1 /First 4', '5 0 << /Type /Font /BaseFont /Helvetica >>');
    $offsets[6] = strlen($body);
    $body .= pdfXrefStreamObject(6, [1 => [1, $offsets[1], 0], 2 => [1, $offsets[2], 0], 4 => $older ?? [1, $offsets[4], 0], 5 => [2, 4, 0],
        6 => [1, $offsets[6], 0]], ' /Root 1 0 R');
    $body .= "startxref\n{$offsets[6]}\n%%EOF\n";
    $offsets[7] = strlen($body);
    $body .= pdfXrefStreamObject(7, [4 => $newest ?? [1, $offsets[4], 0], 7 => [1, $offsets[7], 0]], " /Root 1 0 R /Prev {$offsets[6]}");

    return $body."startxref\n{$offsets[7]}\n%%EOF\n";
}

const OBJSTM_JS = '5 0 << /Type /Action /S /JavaScript /JS (app.alert(1)) >>';

it('refuses active content written in plain text, also with #xx escapes', function (string $pdf): void {
    expect(pdfCheck($pdf))->toBe('active_content');
})->with([
    'javascript' => ["%PDF-1.7\n1 0 obj << /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >> endobj\n%%EOF"],
    'escaped name' => ["%PDF-1.7\n1 0 obj << /S /J#61vaScript >> endobj\n%%EOF"],
    'embedded file' => ["%PDF-1.7\n1 0 obj << /Type /EmbeddedFile /Length 3 >> stream\nabc\nendstream endobj\n%%EOF"],
    'launch action' => ["%PDF-1.7\n1 0 obj << /S /Launch /F (cmd.exe) >> endobj\n%%EOF"],
    // /Type is optional on an embedded file stream: the file spec's /EF key is what attaches it.
    'attached file without /Type' => ["%PDF-1.7\n1 0 obj << /Type /Filespec /F (a.exe) /EF << /F 2 0 R >> >> endobj\n2 0 obj << /Length 3 >> stream\nabc\nendstream endobj\n%%EOF"],
    'file attachment annotation' => ["%PDF-1.7\n1 0 obj << /Type /Annot /Subtype /FileAttachment /FS 3 0 R >> endobj\n%%EOF"],
    'sound annotation' => ["%PDF-1.7\n1 0 obj << /Type /Annot /Subtype /Sound /Sound 3 0 R >> endobj\n%%EOF"],
]);

it('refuses every active name on the list', function (string $name): void {
    expect(pdfCheck("%PDF-1.7\n1 0 obj << /{$name} 4 0 R >> endobj\n%%EOF"))->toBe('active_content');
})->with(['JavaScript', 'JS', 'EmbeddedFile', 'EmbeddedFiles', 'EF', 'FileAttachment', 'Launch', 'AA', 'XFA',
    'RichMedia', 'OnInstantiate', '3D', 'Rendition', 'Movie', 'Sound', 'SubmitForm', 'ImportData', 'GoToE', 'GoToR']);

it('finds a name that sits across two 64 KiB reads', function (): void {
    $pdf = "%PDF-1.7\n".str_repeat('x', 65536 - 9 - 4).'/JavaScript'."\n%%EOF";

    expect(pdfCheck($pdf))->toBe('active_content');
});

it('finds JavaScript hidden in a compressed object stream', function (string $dict, string $data): void {
    expect(pdfCheck(pdfWith(pdfStreamObject(4, $dict, $data))))->toBe('active_content');
})->with([
    'flate' => ['/Type /ObjStm /N 1 /First 4 /Filter /FlateDecode', (string) gzcompress(OBJSTM_JS)],
    'flate in a filter array' => ['/Type /ObjStm /N 1 /First 4 /Filter [/FlateDecode]', (string) gzcompress(OBJSTM_JS)],
    'escaped type name' => ['/Type /Obj#53tm /N 1 /First 4 /Filter /Fl#61teDecode', (string) gzcompress(OBJSTM_JS)],
    'no filter' => ['/Type /ObjStm /N 1 /First 4', OBJSTM_JS],
    'name after more than one 4 KiB inflate slice' => ['/Type /ObjStm /N 1 /First 4 /Filter /FlateDecode',
        (string) gzcompress(bin2hex(random_bytes(6000)).' /JS (x)')],
    'no /Type, but /First: readers still parse it as objects' => ['/Subtype /Image /N 1 /First 4 /Filter /FlateDecode', (string) gzcompress(OBJSTM_JS)],
    // Inline image data is skipped only in page content; a reader parsing objects does not know "ID".
    'inline image operator in an object stream' => ['/Type /ObjStm /N 1 /First 4', '5 0 << /X ID /JS (x) EI >>'],
    'dictionary with a string that looks like its end' => ['/X (>> endobj stream <<) /Type /ObjStm /N 1 /First 4 /Filter /FlateDecode', (string) gzcompress(OBJSTM_JS)],
]);

it('lets a normal PDF through: compressed and plain page content, fonts, images, metadata, OpenAction to a link', function (): void {
    $pdf = pdfWith(
        "3 0 obj\n<< /OpenAction << /S /URI /URI (https://lab.example/report) >> /JSONData (x) >>\nendobj\n",
        pdfStreamObject(4, '/Filter /FlateDecode', (string) gzcompress("BT /F1 12 Tf 72 712 Td (HbA1c 8.1 percent) Tj ET\n")),
        pdfStreamObject(5, '/Type /ObjStm /N 1 /First 4 /Filter /FlateDecode', (string) gzcompress('6 0 << /Type /Font /BaseFont /Helvetica >>')),
        // A font program is binary: its bytes are never read as names, compressed or not.
        pdfStreamObject(7, '/Length1 9 /Filter /FlateDecode', (string) gzcompress("\x00\x01/JS /AA \xFF")),
        pdfStreamObject(8, '/Type /XObject /Subtype /Image /Width 8 /Height 8 /Filter /DCTDecode', HostilePdf::jpeg()."\xFF\xD9/JS /AA ".random_bytes(64)),
        pdfStreamObject(9, '/Type /XObject /Subtype /Image /Width 9 /Height 1 /BitsPerComponent 8 /ColorSpace /DeviceGray /Filter /LZWDecode', "\x80\x0B\x60\x50\x22\x0C\x0C\x85\x01/JS /AA "),
        pdfStreamObject(10, '/Type /XObject /Subtype /Image /Width 4 /Height 4', "\x00/JS (\xFF/AA \x01"),
        pdfStreamObject(11, '/Length1 12', "\x00\x01\x00\x00(/JS /AA \xFF"),
        pdfStreamObject(12, '/Type /Metadata /Subtype /XML', '<x:xmpmeta><dc:title>Report (draft</dc:title></x:xmpmeta>'),
        pdfStreamObject(13, '/N 3 /Alternate /DeviceRGB', "\x00\x00\x0C(/JS acsp"),
        // Plain page content is read as PDF syntax: names in strings and inline image data are not names.
        pdfStreamObject(14, '', "BT /F1 12 Tf (see /JS docs) Tj ET\nq BI /W 4 /H 1 /BPC 8 /CS /G ID \x00/JS (\xFF EI Q\n"),
        pdfStreamObject(15, '/Filter /FlateDecode /DecodeParms << /Predictor 1 >>', (string) gzcompress('BT ET')),
    );

    expect(pdfCheck($pdf))->toBeNull();
});

it('reads plain (unfiltered) page content for active names', function (): void {
    expect(pdfCheck(pdfWith(pdfStreamObject(4, '', "BT /JS 12 Tf (x) Tj ET\n"))))->toBe('active_content');
});

it('reads strings and comments as wholes: a name written inside them is not a name', function (): void {
    $pdf = pdfWith("3 0 obj\n<< /Title (How to use /JS and /AA \\) safely \\(see (nested /Launch)\\)) >> % /JavaScript in a comment\nendobj\n");

    expect(pdfCheck($pdf))->toBeNull();
});

it('refuses, fails closed, what it cannot read', function (string $dict, string $data): void {
    expect(pdfCheck(pdfWith(pdfStreamObject(4, $dict, $data))))->toBe('pdf_unreadable');
})->with([
    'LZW object stream' => ['/Type /ObjStm /N 1 /First 4 /Filter /LZWDecode', 'compressed-by-lzw'],
    'image filter on an object stream' => ['/Type /ObjStm /N 1 /First 4 /Filter /DCTDecode', "\xFF\xD8\xFF"],
    'filter given by reference' => ['/Filter 9 0 R', 'x'],
    'broken flate data' => ['/Filter /FlateDecode', 'this is not zlib data at all'],
    'cut-off flate data' => ['/Filter /FlateDecode', substr((string) gzcompress(str_repeat('BT ET ', 5000)), 0, 40)],
    'key given twice' => ['/Filter /FlateDecode /Filter /LZWDecode', (string) gzcompress('BT ET')],
    'object stream with a predictor' => ['/Type /ObjStm /N 1 /Filter /FlateDecode /DecodeParms << /Predictor 12 >>', (string) gzcompress(OBJSTM_JS)],
    'object stream with a predictor in a parameter array' => ['/Type /ObjStm /N 1 /First 4 /Filter [/FlateDecode] /DecodeParms [<< /Predictor 12 >>]', (string) gzcompress(OBJSTM_JS)],
    'decode parameters by reference' => ['/Filter /FlateDecode /DecodeParms 9 0 R', (string) gzcompress('BT ET')],
    'decode parameters of an unknown shape' => ['/Filter /FlateDecode /DecodeParms [/Predictor]', (string) gzcompress('BT ET')],
    'a decode parameter by reference' => ['/Filter /FlateDecode /DecodeParms << /Predictor 9 0 R >>', (string) gzcompress('BT ET')],
    'data in an external file' => ['/F (data.bin) /FFilter /FlateDecode', ''],
    'endstream inside the data' => ['', 'BT (endstream) Tj ET'],
]);

it('refuses a stream whose /Length is missing, indirect or not a whole number', function (string $length): void {
    $object = "4 0 obj\n<< {$length} >>\nstream\nBT ET\nendstream\nendobj\n";

    expect(pdfCheck(pdfWith($object)))->toBe('pdf_unreadable');
})->with([
    'missing' => ['/Filter /FlateDecode'],
    'by reference' => ['/Length 5 0 R'],
    'negative' => ['/Length -5'],
    'real number' => ['/Length 5.0'],
]);

it('refuses a stream whose /Length disagrees with where it ends', function (): void {
    // A reader trusting /Length 2 would read the bytes after it as objects; this check would not have.
    $pdf = "%PDF-1.7\n4 0 obj\n<< /Length 2 >>\nstream\nab 5 0 obj << /S /Launch >> endobj\nendstream\nendobj\n%%EOF";

    expect(pdfCheck(str_replace('/Launch', '/Next', $pdf)))->toBe('pdf_unreadable');
});

it('refuses a stream that is never closed', function (): void {
    expect(pdfCheck("%PDF-1.7\n4 0 obj\n<< /Type /ObjStm /N 1 /First 4 /Length 99 >>\nstream\n".OBJSTM_JS))->toBe('pdf_unreadable');
});

it('refuses a zip bomb: one stream inflating past 32 MB', function (): void {
    expect(pdfCheck(pdfWith(pdfStreamObject(4, '/Filter /FlateDecode', zeroBomb(33)))))->toBe('pdf_unreadable');
});

it('refuses many streams that together inflate past 64 MB', function (): void {
    $bomb = zeroBomb(22);

    expect(pdfCheck(pdfWith(pdfStreamObject(4, '/Filter /FlateDecode', zeroBomb(1)))))->toBeNull()
        ->and(pdfCheck(pdfWith(...array_map(fn (int $n) => pdfStreamObject($n, '/Filter /FlateDecode', $bomb), [4, 5, 6]))))
        ->toBe('pdf_unreadable');
});

it('caps nesting at 64 levels of dictionaries and arrays', function (string $open, string $close): void {
    $nested = fn (int $levels): string => pdfWith("3 0 obj\n".str_repeat($open, $levels).'1'.str_repeat($close, $levels)."\nendobj\n");

    expect(pdfCheck($nested(64)))->toBeNull()
        ->and(pdfCheck($nested(65)))->toBe('pdf_unreadable');
})->with([
    'dictionaries' => ['<< /A ', ' >>'],
    'arrays' => ['[ ', ' ]'],
]);

it('caps one dictionary or array at 10,000 tokens', function (): void {
    $sized = fn (int $count): string => pdfWith("3 0 obj\n<< /K [".str_repeat('1 ', $count)."] >>\nendobj\n");

    // Tokens: /K, [ , the numbers, ].
    expect(pdfCheck($sized(9997)))->toBeNull()
        ->and(pdfCheck($sized(9998)))->toBe('pdf_unreadable');
});

it('caps the whole file at 2,000,000 tokens, object streams included', function (): void {
    // 101 objects of 9,997 tokens each (one value stays under 10,000): about 1,010,000 tokens in the object stream.
    $value = '['.str_repeat('1 ', 9995).']';
    $header = implode(' ', array_map(fn (int $k): string => (100 + $k).' '.($k * (strlen($value) + 1)), range(0, 100))).' ';
    $objStm = (string) gzcompress($header.implode(' ', array_fill(0, 101, $value)));
    $dict = '/Type /ObjStm /N 101 /First '.strlen($header).' /Filter /FlateDecode';
    $plain = "3 0 obj\n".str_repeat('1 ', 1_000_000)."\nendobj\n";

    expect(pdfCheck(pdfWith(pdfStreamObject(4, $dict, $objStm))))->toBeNull()
        ->and(pdfCheck(pdfWith($plain, pdfStreamObject(4, $dict, $objStm))))
        ->toBe('pdf_unreadable');
});

it('refuses an encrypted PDF as pdf_encrypted, found before any stream is inflated', function (string $pdf): void {
    expect(pdfCheck($pdf))->toBe('pdf_encrypted');
})->with([
    'trailer' => [pdfBuild([], trailerExtra: ' /Encrypt 3 0 R')],
    'xref stream' => [pdfWithXrefStream(extraDict: ' /Encrypt 3 0 R')],
    // Encrypted streams do not inflate: the encryption must be found first, from the plain syntax.
    'encrypted stream before the trailer' => [pdfBuild([pdfStreamObject(4, '/Filter /FlateDecode', random_bytes(300))], trailerExtra: ' /Encrypt 3 0 R')],
    // Honest writers never escape it; the full pass still finds the name.
    'escaped name in the trailer' => [pdfBuild([], trailerExtra: ' /Encr#79pt 3 0 R')],
    // Encrypted link text is unreadable bytes: the encryption is still what the person is told.
    'encrypted link text' => [pdfBuild(["3 0 obj\n<< /S /URI /URI <9A3F0C11> >>\nendobj\n"], trailerExtra: ' /Encrypt 3 0 R')],
    'link by reference' => [pdfBuild(["3 0 obj\n<< /S /URI /URI 7 0 R >>\nendobj\n"], trailerExtra: ' /Encrypt 3 0 R')],
    'active names and encryption: encryption is told first' => [pdfBuild(["3 0 obj\n<< /S /JavaScript /JS (x) >>\nendobj\n"], trailerExtra: ' /Encrypt 3 0 R')],
]);

it('does not take /Encrypt written inside a string or inside stream data as encryption', function (): void {
    $pdf = pdfWith(
        "3 0 obj\n<< /Title (how /Encrypt works) >>\nendobj\n",
        pdfStreamObject(4, '/Type /XObject /Subtype /Image /Width 1 /Height 1', "\x00 /Encrypt \xFF"),
    );

    expect(pdfCheck($pdf))->toBeNull();
});

it('gives a message that tells the person to save the PDF without a password', function (): void {
    $refused = PdfActiveContent::check(pdfBytesStream(pdfBuild([], trailerExtra: ' /Encrypt 3 0 R')));

    expect($refused?->getMessage())->toContain('without a password');
});

it('accepts indirect stream lengths that resolve to the data length (CamScanner shape)', function (): void {
    expect(pdfCheck(pdfBuild(pdfLengthsCamScanner())))->toBeNull();
});

it('refuses an indirect stream length it can not resolve to the data length', function (Closure $objects): void {
    expect(pdfCheck(pdfBuild($objects())))->toBe('pdf_unreadable');
})->with([
    'length object missing' => [fn () => [pdfLengthStream(4, '6 0 R')]],
    'generation differs' => [fn () => [pdfLengthStream(4, '6 1 R'), pdfLengthObject(6, (string) strlen(PDF_LENGTH_DATA))]],
    'not a whole number' => [fn () => [pdfLengthStream(4, '6 0 R'), pdfLengthObject(6, strlen(PDF_LENGTH_DATA).'.0')]],
    'negative' => [fn () => [pdfLengthStream(4, '6 0 R'), pdfLengthObject(6, '-'.strlen(PDF_LENGTH_DATA))]],
    'a name' => [fn () => [pdfLengthStream(4, '6 0 R'), pdfLengthObject(6, '/Length')]],
    'a reference to a reference' => [fn () => [pdfLengthStream(4, '6 0 R'), pdfLengthObject(6, '7 0 R'), pdfLengthObject(7, (string) strlen(PDF_LENGTH_DATA))]],
    'too short' => [fn () => [pdfLengthStream(4, '6 0 R'), pdfLengthObject(6, (string) (strlen(PDF_LENGTH_DATA) - 5))]],
    'too long' => [fn () => [pdfLengthStream(4, '6 0 R'), pdfLengthObject(6, (string) (strlen(PDF_LENGTH_DATA) + 5))]],
    'only inside an object stream' => [fn () => [pdfLengthStream(4, '6 0 R'),
        pdfStreamObject(5, '/Type /ObjStm /N 1 /First 4', '6 0 '.strlen(PDF_LENGTH_DATA))]],
]);

it('refuses a length object redefined later with a different value (the xref names the later one)', function (): void {
    $objects = [pdfLengthStream(4, '6 0 R'), pdfLengthObject(6, (string) strlen(PDF_LENGTH_DATA)), pdfLengthObject(6, '2')];

    expect(pdfCheck(pdfBuild($objects)))->toBe('pdf_unreadable');
});

it('refuses an indirect stream length listed in an object stream by the xref stream', function (): void {
    $stream = "7 0 obj\n<< /Length 5 0 R >>\nstream\n".PDF_LENGTH_DATA."\nendstream\nendobj\n";

    expect(pdfCheck(pdfWithXrefStream(extra: [7 => $stream])))->toBe('pdf_unreadable')
        ->and(pdfCheck(pdfWithXrefStream(extra: [7 => pdfStreamObject(7, '', PDF_LENGTH_DATA)])))->toBeNull();
});

it('refuses a PDF with no usable xref: readers would rebuild it from bytes this check does not read', function (string $pdf): void {
    expect(pdfCheck($pdf))->toBe('pdf_unreadable');
})->with([
    'no xref at all' => ["%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"],
    'an xref table but no startxref' => [(string) preg_replace('/startxref\n\d+\n/', '', pdfWith())],
]);

it('ignores the unused fields of free xref entries, as some writers put 65536 there', function (): void {
    expect(pdfCheck(str_replace('0000000000 65535 f', '0000000000 65536 f', pdfWith())))->toBeNull()
        ->and(pdfCheck(str_replace('0000000009 00000 n', '0000000009 65536 n', pdfWith())))->toBe('pdf_unreadable');
});

it('refuses a stream that claims to be both an xref stream and an object stream', function (string $extra): void {
    $body = "%PDF-1.7\n".PDF_CATALOG.PDF_PAGES;
    $at = strlen($body);
    $body .= pdfXrefStreamObject(6, [1 => [1, 9, 0], 2 => [1, pdfPagesAt(), 0], 6 => [1, $at, 0]], " /Root 1 0 R{$extra}");

    expect(pdfCheck($body."startxref\n{$at}\n%%EOF\n"))->toBe('pdf_unreadable')
        ->and(pdfCheck(str_replace($extra, '', $body)."startxref\n{$at}\n%%EOF\n"))->toBeNull();
})->with([' /First 4', ' /N 1']);

it('resolves the object stream of a compressed entry the way a reader does: newest section first', function (): void {
    // The newest section lists object 4 at its real place: an older entry saying 4 is free is overridden.
    expect(pdfCheck(pdfObjectStreamUpdate(older: [0, 0, 0])))->toBeNull()
        // Every compressed entry is checked, superseded or not: object 4 is not in object stream 4's header.
        ->and(pdfCheck(pdfObjectStreamUpdate(older: [2, 4, 0])))->toBe('pdf_unreadable')
        // The newest section says object 4 is itself compressed: no object stream holds object 5.
        ->and(pdfCheck(pdfObjectStreamUpdate(newest: [2, 4, 0])))->toBe('pdf_unreadable')
        // The newest section says object 4 is free.
        ->and(pdfCheck(pdfObjectStreamUpdate(newest: [0, 0, 0])))->toBe('pdf_unreadable');
});

it('requires the exact object stream the xref names, not another object with its number', function (): void {
    // Object 4 is defined twice: the real object stream, and an image the xref points at instead.
    $image = "7 0 obj\n<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /Length 3 >>\nstream\nabc\nendstream\nendobj\n";
    $at = (int) strpos(pdfWithXrefStream(extra: [7 => $image]), '7 0 obj');
    $pdf = substr_replace(pdfWithXrefStream([4 => [1, $at, 0], 7 => [0, 0, 0]], extra: [7 => $image]), '4', $at, 1);

    expect(pdfCheck($pdf))->toBe('pdf_unreadable');
});

it('refuses an object stream number defined twice, even when both are object streams', function (): void {
    $second = pdfStreamObject(7, '/Type /ObjStm /N 1 /First 4', '5 0 << /Type /Font /BaseFont /Courier >>');
    $at = (int) strpos(pdfWithXrefStream(extra: [7 => $second]), '7 0 obj');
    $pdf = substr_replace(pdfWithXrefStream([4 => [1, $at, 0], 7 => [0, 0, 0]], extra: [7 => $second]), '4', $at, 1);

    expect(pdfCheck($pdf))->toBe('pdf_unreadable');
});

it('caps xref stream work before decoding its rows', function (string $dict, int $rows, int $width): void {
    expect(pdfCheck(pdfFreeRowsXref('/Size 7 /W [1 4 2]', 7, 7)))->toBeNull()
        ->and(pdfCheck(pdfFreeRowsXref($dict, $rows, $width)))->toBe('pdf_unreadable');
})->with([
    '/Size over 1,000,000' => ['/Size 1000001 /W [1 4 2]', 1_000_001, 7],
    '/Size more than the file can hold' => ['/Size 5000 /W [1 4 2]', 5000, 7],
    '/Index counts more than the file can hold' => ['/Size 7 /Index [0 5000] /W [1 4 2]', 5000, 7],
    'rows narrower than 2 bytes' => ['/Size 7 /W [1 0 0]', 7, 1],
]);

it('counts xref stream rows against the shared token budget', function (): void {
    $rows = 600_000;
    $xref = fn (int $at): string => pdfStreamObject(6, "/Type /XRef /Size {$rows} /W [1 4 2] /Root 1 0 R /Filter /FlateDecode",
        (string) gzcompress("\0\0\0\0\0\0\0\x01".pack('N', 9)."\0\0\x01".pack('N', pdfPagesAt())."\0\0".str_repeat("\0", 7 * ($rows - 3))));
    $file = function (string $filler) use ($xref): string {
        $body = "%PDF-1.7\n".PDF_CATALOG.PDF_PAGES.$filler;
        $at = strlen($body);

        return $body.$xref($at)."startxref\n{$at}\n%%EOF\n";
    };

    // 1,500,000 plain tokens + 600,000 rows is over 2,000,000; the same bytes as one comment are not.
    expect(pdfCheck($file("3 0 obj\n".str_repeat('1 ', 1_500_000)."\nendobj\n")))->toBe('pdf_unreadable')
        ->and(pdfCheck($file('%'.str_repeat('1 ', 1_500_000)."\n")))->toBeNull();
});

it('checks every classic xref entry lands on an object header the pass read', function (): void {
    $plain = "3 0 obj\n<< /T (a plain title) >>\nendobj\n";
    $inString = "3 0 obj\n<< /T (4 0 obj << /S /Launch >> endobj) >>\nendobj\n";

    expect(pdfCheck(pdfBuild([$plain])))->toBeNull()
        ->and(pdfCheck(pdfBuild([$plain], fn (string $body, array $offsets) => [1 => $offsets[1] + 1] + $offsets)))
        ->toBe('pdf_unreadable')
        // An entry pointing at "4 0 obj" written inside a string.
        ->and(pdfCheck(pdfBuild([$inString], fn (string $body, array $offsets) => $offsets + [4 => (int) strpos($body, '4 0 obj')])))
        ->toBe('pdf_unreadable')
        // An entry whose object number differs from the header it points at.
        ->and(pdfCheck(pdfBuild([$plain], fn (string $body, array $offsets) => $offsets + [4 => $offsets[3]])))
        ->toBe('pdf_unreadable');
});

it('accepts an xref entry on the whitespace right before its header, as readers skip it (Microsoft Print to PDF)', function (): void {
    $objects = ["3 0 obj\n<< /A 1 >>\nendobj\n", "\r\n 4 0 obj\n<< /B 2 >>\nendobj\n"];
    $shift = fn (int $by): Closure => fn (string $body, array $offsets) => [4 => $offsets[4] - $by] + $offsets;
    $build = function (array $objects, Closure $adjust): string {
        $body = "%PDF-1.7\n".PDF_CATALOG.PDF_PAGES;
        $offsets = [1 => 9, 2 => pdfPagesAt()];
        foreach ($objects as $object) {
            preg_match('/(\d+) 0 obj/', $object, $match, PREG_OFFSET_CAPTURE);
            $offsets[(int) $match[1][0]] = strlen($body) + $match[0][1];
            $body .= $object;
        }

        return $body.pdfXrefSection($adjust($body, $offsets), strlen($body));
    };

    expect(pdfCheck($build($objects, $shift(0))))->toBeNull()
        ->and(pdfCheck($build($objects, $shift(1))))->toBeNull()
        // The whole run: "\r\n " and the line end after the previous "endobj".
        ->and(pdfCheck($build($objects, $shift(4))))->toBeNull()
        // Past the whitespace: into "endobj".
        ->and(pdfCheck($build($objects, $shift(5))))->toBe('pdf_unreadable')
        // A comment between the offset and the header is not plain whitespace.
        ->and(pdfCheck($build(["3 0 obj\n<< /A 1 >>\nendobj\n", "\n%c\n4 0 obj\n<< /B 2 >>\nendobj\n"], $shift(4))))
        ->toBe('pdf_unreadable');
});

it('refuses an xref entry pointing inside a stream body', function (): void {
    $hidden = pdfStreamObject(4, '/Type /XObject /Subtype /Image /Width 1 /Height 1', "5 0 obj\n<< /S /Next >>\nendobj\n");

    expect(pdfCheck(pdfBuild([$hidden], fn (string $body, array $offsets) => $offsets + [5 => (int) strpos($body, '5 0 obj')])))
        ->toBe('pdf_unreadable');
});

it('checks every section of an incrementally updated file, and where startxref and /Prev point', function (): void {
    $first = pdfBuild(["3 0 obj\n<< /A 1 >>\nendobj\n"]);
    $firstXref = (int) strpos($first, "\nxref\n") + 1;
    $update = fn (string $base, int $prev, int $offsetShift = 0): string => $base."7 0 obj\n<< /B 2 >>\nendobj\n"
        .pdfXrefSection([7 => strlen($base) + $offsetShift], strlen($base) + strlen("7 0 obj\n<< /B 2 >>\nendobj\n"), " /Prev {$prev}");
    $brokenFirst = pdfBuild(["3 0 obj\n<< /A 1 >>\nendobj\n"], fn (string $body, array $offsets) => [3 => $offsets[3] + 2] + $offsets);

    expect(pdfCheck($update($first, $firstXref)))->toBeNull()
        ->and(pdfCheck($update($brokenFirst, (int) strpos($brokenFirst, "\nxref\n") + 1)))->toBe('pdf_unreadable')
        ->and(pdfCheck($update($first, 10)))->toBe('pdf_unreadable')
        ->and(pdfCheck($update($first, $firstXref, 1)))->toBe('pdf_unreadable');
});

it('reads only the last startxref as the reader does: a linearized first page section may say startxref 0', function (): void {
    $early = "%PDF-1.7\n".PDF_CATALOG.PDF_PAGES;
    $tail = "3 0 obj\n<< /A 1 >>\nendobj\n";
    $build = function (string $earlyValue) use ($early, $tail): string {
        $middle = "startxref\n{$earlyValue}\n%%EOF\n";
        $body = $early.$middle;
        $offsets = [1 => 9, 2 => pdfPagesAt(), 3 => strlen($body)];
        $body .= $tail;

        return $body.pdfXrefSection($offsets, strlen($body));
    };

    expect(pdfCheck($build('0')))->toBeNull()
        ->and(pdfCheck($build('77')))->toBe('pdf_unreadable');
});

it('does not take "N G << >> obj" as an object header', function (): void {
    $body = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n";
    $offsets = [1 => 9, 3 => strlen($body)];
    $body .= "3 0 << >> obj\n<< /A 1 >>\nendobj\n";
    $pdf = $body.pdfXrefSection($offsets, strlen($body));

    expect(pdfCheck($pdf))->toBe('pdf_unreadable');
});

it('refuses a startxref that points at an xref table hidden in image data', function (): void {
    $hiddenXref = "xref\n0 1\n0000000000 65535 f \ntrailer\n<< /Size 1 >>\n";
    $pdf = pdfBuild([pdfStreamObject(4, '/Type /XObject /Subtype /Image /Width 1 /Height 1', $hiddenXref)]);
    $pdf = preg_replace('/startxref\n\d+/', 'startxref'."\n".strpos($pdf, "xref\n0 1\n0000000000 65535 f \ntrailer\n<< /Size 1 >>"), $pdf);

    expect(pdfCheck((string) $pdf))->toBe('pdf_unreadable');
});

it('reads xref streams: widths, PNG Up predictor, entries in object streams', function (): void {
    expect(pdfCheck(pdfWithXrefStream()))->toBeNull()
        ->and(pdfCheck(pdfWithXrefStream(predictor: 1)))->toBeNull();
});

it('refuses xref stream entries that do not land where they claim', function (array $rows): void {
    expect(pdfCheck(pdfWithXrefStream($rows)))->toBe('pdf_unreadable');
})->with([
    'type 2 entry in an object that is not an object stream' => [[5 => [2, 1, 0]]],
    'type 2 entry in an object stream that does not exist' => [[5 => [2, 9, 0]]],
    'type 1 entry off by one' => [[1 => [1, 10, 0]]],
]);

it('refuses an xref stream predictor it does not decode', function (): void {
    expect(pdfCheck(pdfWithXrefStream(predictor: 2)))->toBe('pdf_unreadable');
});

/** A link annotation whose /URI is $uri, written as given (a literal or hex string). */
function pdfLink(string $uri): string
{
    return pdfWith("3 0 obj\n<< /Type /Annot /Subtype /Link /A << /S /URI /URI {$uri} >> >>\nendobj\n");
}

it('refuses a link to a script, a data URL or a local file, however the string is written', function (string $uri): void {
    expect(pdfCheck(pdfLink($uri)))->toBe('active_content');
})->with([
    'javascript' => ['(javascript:app.alert(1))'],
    'upper case after spaces' => ['(  JavaScript:alert(1))'],
    'control character first' => ["(\x01javascript:alert(1))"],
    'tab escape inside the scheme' => ['(java\\tscript:alert(1))'],
    'line continuation inside the scheme' => ["(java\\\nscript:alert(1))"],
    'octal escapes' => ['(\\152\\141vascript:alert(1))'],
    'hex string' => ['<'.bin2hex('javascript:alert(1)').'>'],
    'hex string with spaces and an odd end' => ['<6A 61 76 61 73 63 72 69 70 74 3A 3>'],
    'utf-16 with a byte order mark' => ['<FEFF'.bin2hex((string) mb_convert_encoding('javascript:alert(1)', 'UTF-16BE', 'UTF-8')).'>'],
    'vbscript' => ['(vbscript:msgbox)'],
    'data url' => ['(data:text/html;base64,PHNjcmlwdD4=)'],
    'local file' => ['(file:///C:/Windows/System32/cmd.exe)'],
]);

it('finds a script link inside a compressed object stream too', function (): void {
    $objects = '5 0 << /S /URI /URI (javascript:alert(1)) >>';

    expect(pdfCheck(pdfWith(pdfStreamObject(4, '/Type /ObjStm /N 1 /First 4 /Filter /FlateDecode', (string) gzcompress($objects)))))
        ->toBe('active_content');
});

it('keeps web, mail and phone links', function (string $uri): void {
    expect(pdfCheck(pdfLink($uri)))->toBeNull();
})->with([
    'https' => ['(https://lab.example/report?id=7)'],
    'http with "javascript:" later on' => ['(http://lab.example/javascript:help)'],
    'mailto' => ['(mailto:lab@example.com)'],
    'tel' => ['<'.bin2hex('tel:+8801700000000').'>'],
]);

it('refuses a link padded so the scheme sits past a decoding limit', function (string $uri): void {
    expect(pdfCheck(pdfLink($uri)))->toBe('active_content');
})->with([
    'hex string after 8200 spaces' => ['<'.str_repeat(' ', 8200).bin2hex('javascript:alert(1)').'>'],
    'literal after 2100 line joins' => ['('.str_repeat("\\\n", 2100).'javascript:alert(1))'],
    'literal after 4100 spaces' => ['('.str_repeat(' ', 4100).'javascript:alert(1))'],
]);

it('reads link text in UTF-16BE, UTF-16LE and UTF-8 with a byte order mark', function (string $uri): void {
    expect(pdfCheck(pdfLink($uri)))->toBe('active_content');
})->with([
    'utf-16le' => ['<FFFE'.bin2hex((string) mb_convert_encoding('javascript:alert(1)', 'UTF-16LE', 'UTF-8')).'>'],
    'utf-8 bom' => ['<EFBBBF'.bin2hex('javascript:alert(1)').'>'],
    'utf-16be after spaces' => ['<FEFF'.bin2hex((string) mb_convert_encoding('  javascript:alert(1)', 'UTF-16BE', 'UTF-8')).'>'],
]);

it('allows only web, mail and phone links: any other scheme or a bare path is refused', function (string $uri): void {
    expect(pdfCheck(pdfLink($uri)))->toBe('active_content');
})->with([
    'ftp' => ['(ftp://files.example/x.exe)'],
    'smb' => ['(smb://server/share)'],
    'relative path' => ['(report/page2.html)'],
    'network path' => ['(//evil.example/x)'],
    'windows share' => ['(\\\\\\\\server\\\\share)'],
    'empty' => ['()'],
    'http written with a non-breaking space first' => ['<FEFF00A0'.bin2hex((string) mb_convert_encoding('http://x', 'UTF-16BE', 'UTF-8')).'>'],
]);

it('keeps web links however their text is written', function (string $uri): void {
    expect(pdfCheck(pdfLink($uri)))->toBeNull();
})->with([
    'upper case after spaces' => ['(  HTTPS://Lab.Example/R)'],
    'utf-16be' => ['<FEFF'.bin2hex((string) mb_convert_encoding('https://lab.example/', 'UTF-16BE', 'UTF-8')).'>'],
    'utf-16le' => ['<FFFE'.bin2hex((string) mb_convert_encoding('mailto:lab@example.com', 'UTF-16LE', 'UTF-8')).'>'],
    'line join in the middle' => ["(https://lab.\\\nexample/)"],
]);

it('refuses a link text over 64 KB: it can not be checked', function (): void {
    expect(pdfCheck(pdfLink('(https://lab.example/'.str_repeat('a', 70_000).')')))->toBe('pdf_unreadable');
});

it('refuses a link address that is not a text string', function (string $value): void {
    expect(pdfCheck(pdfLink($value)))->toBe('pdf_unreadable');
})->with([
    'reference' => ['7 0 R'],
    'number' => ['5'],
    'signed number' => ['-5'],
    'name' => ['/javascript:alert'],
    'array' => ['[(javascript:alert(1))]'],
    'null' => ['null'],
    // A dictionary under /URI is allowed: it is how the catalog's URI dictionary looks; its /Base is checked.
]);

it('tells /URI as a key from /URI as the action type, in any order', function (string $dict): void {
    expect(pdfCheck(pdfWith("3 0 obj\n<< /Type /Annot /A {$dict} >>\nendobj\n")))->toBeNull();
})->with([
    'type first' => ['<< /S /URI /URI (https://lab.example/) >>'],
    'type last' => ['<< /URI (https://lab.example/) /S /URI >>'],
    'type between' => ['<< /Type /Action /S /URI /Next 9 0 R /URI (https://lab.example/) >>'],
    'reference before the address' => ['<< /S /URI /Next 9 0 R /URI <'.bin2hex('https://lab.example/').'> >>'],
]);

it('checks the URI dictionary base of the catalog the same way', function (string $base, ?string $reason): void {
    expect(pdfCheck(pdfWith("3 0 obj\n<< /URI << /Base {$base} >> >>\nendobj\n")))->toBe($reason);
})->with([
    'web base' => ['(https://lab.example/)', null],
    'script base' => ['(javascript:alert(1))', 'active_content'],
    'relative base' => ['(reports/)', 'active_content'],
    'number' => ['5', 'pdf_unreadable'],
    'dictionary' => ['<< >>', 'pdf_unreadable'],
]);

it('refuses a trailer whose /Root does not resolve to an object this check read', function (Closure $pdf): void {
    expect(pdfCheck($pdf()))->toBe('pdf_unreadable');
})->with([
    // The catalog hides in image data; the xref lists object 9 as free, so a reader rebuilds and finds it.
    'root free, catalog hidden in an image' => [fn () => str_replace(['/Root 1 0 R', "trailer\n"], ['/Root 9 0 R', "9 1\n0000000000 00001 f \ntrailer\n"], pdfWith(
        pdfStreamObject(4, '/Type /XObject /Subtype /Image /Width 1 /Height 1',
            "9 0 obj\n<< /Type /Catalog /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >>\nendobj\n"),
    ))],
    'root not in the xref' => [fn () => str_replace('/Root 1 0 R', '/Root 9 0 R', pdfWith())],
    'root with another generation' => [fn () => str_replace('/Root 1 0 R', '/Root 1 1 R', pdfWith())],
    'no root' => [fn () => str_replace(' /Root 1 0 R', '', pdfWith())],
    'root not a reference' => [fn () => str_replace('/Root 1 0 R', '/Root << /Type /Catalog >>', pdfWith())],
    'info not in the xref' => [fn () => pdfBuild([], trailerExtra: ' /Info 8 0 R')],
    'another reference that does not resolve' => [fn () => pdfBuild([], trailerExtra: ' /Extra 8 0 R')],
    'xref stream root not listed' => [fn () => str_replace('/Root 1 0 R', '/Root 3 0 R', pdfWithXrefStream())],
]);

it('requires a compressed object to be listed in the header of the object stream the xref names', function (array $rows, string $root): void {
    $other = pdfStreamObject(7, '/Type /ObjStm /N 1 /First 4', '8 0 << /A 1 >>');
    $pdf = str_replace('/Root 1 0 R', $root, pdfWithXrefStream($rows, extra: [7 => $other]));

    expect(pdfCheck(pdfWithXrefStream(extra: [7 => $other])))->toBeNull()
        ->and(pdfCheck($pdf))->toBe('pdf_unreadable');
})->with([
    // Verifier: /Root names object 5 "in" stream 7, which holds only object 8; the real catalog hides in image data.
    'root in a stream that does not hold it' => [[5 => [2, 7, 0]], '/Root 5 0 R'],
    'any entry in a stream that does not hold it' => [[5 => [2, 7, 0]], '/Root 1 0 R'],
    'right stream, wrong index' => [[5 => [2, 4, 1]], '/Root 1 0 R'],
]);

it('refuses an object stream whose header does not list its N objects', function (string $content): void {
    expect(pdfCheck(pdfWithXrefStream(extra: [7 => pdfStreamObject(7, '/Type /ObjStm /N 2 /First 8', $content)])))
        ->toBe('pdf_unreadable');
})->with([
    'one pair for N 2' => ['8 0     << /A 1 >>'],
    'not numbers' => ['8 0 x y << /A 1 >>'],
    'the same object twice' => ['8 0 8 9 << /A 1 >> 2'],
]);

it('checks the /Root of every trailer along /Prev, not only the newest', function (): void {
    $first = str_replace('/Root 1 0 R', '/Root 9 0 R', pdfWith("3 0 obj\n<< /A 1 >>\nendobj\n"));
    $object = "7 0 obj\n<< /B 2 >>\nendobj\n";
    $update = $first.$object.pdfXrefSection([7 => strlen($first)], strlen($first) + strlen($object),
        ' /Prev '.((int) strpos($first, "\nxref\n") + 1));

    expect(pdfCheck($update))->toBe('pdf_unreadable')
        ->and(pdfCheck(str_replace('/Root 9 0 R', '/Root 1 0 R', $update)))->toBeNull();
});

it('accepts a /Root and /Info that resolve, also through an object stream', function (): void {
    expect(pdfCheck(pdfBuild(["3 0 obj\n<< /Title (Lab) >>\nendobj\n"], trailerExtra: ' /Info 3 0 R')))->toBeNull()
        ->and(pdfCheck(str_replace('/Root 1 0 R', '/Root 5 0 R', pdfWithXrefStream(object5: '<< /Type /Catalog /Pages 2 0 R >>'))))->toBeNull();
});

/** An image XObject whose raw bytes (never read as syntax) are $data. */
function pdfImage(int $number, string $data, string $filter = '/DCTDecode'): string
{
    // A picture must hold the size it says: a real start and end in place of the two bytes every JPEG has.
    $data = HostilePdf::jpeg()."\xFF\xD9".substr($data, 2);

    return pdfStreamObject($number, "/Type /XObject /Subtype /Image /Width 8 /Height 8 /BitsPerComponent 8 /Filter {$filter}", $data);
}

/** Random bytes that can hold no object header and no structure keyword: "o", "t" and "x" are replaced. */
function pdfNoise(int $bytes): string
{
    return strtr(random_bytes($bytes), 'otx', 'puy');
}

/** Verifier round 4 repro: a catalog with an OpenAction to a script, as raw bytes a repairing reader would find. */
const PDF_HIDDEN_CATALOG = '1 0 obj << /Type /Catalog /Pages 2 0 R /OpenAction 9 0 R >> endobj 9 0 obj << /S /JavaScript /JS (app.alert\\(1\\)) >> endobj';

it('refuses object syntax hidden in stream bytes, where a reader repairing the file would find it', function (Closure $pdf): void {
    expect(pdfCheck($pdf()))->toBe('pdf_unreadable');
})->with([
    'verifier repro: catalog without /Pages, the real one in image bytes' => [fn () => pdfBuild(
        [pdfImage(4, "\xFF\xD8\xFF\xE0".PDF_HIDDEN_CATALOG."\xFF\xD9")], catalog: '<< /Type /Catalog >>')],
    'verifier repro: /Pages null' => [fn () => pdfBuild(
        [pdfImage(4, "\xFF\xD8\xFF\xE0".PDF_HIDDEN_CATALOG."\xFF\xD9")], catalog: '<< /Type /Catalog /Pages null >>')],
    'verifier repro: /Kids [3 5 R], the page hidden in image bytes' => [fn () => pdfBuild(
        [pdfImage(4, "\xFF\xD8\n3 5 obj\n<< /Type /Page /Parent 2 0 R /AA << /O 9 0 R >> >>\nendobj\n9 0 obj << /S /JavaScript /JS (x) >> endobj\n")],
        pages: '<< /Type /Pages /Kids [3 5 R] /Count 1 >>')],
    'a sound catalog, hidden objects in image bytes all the same' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8\xFF\xE0".PDF_HIDDEN_CATALOG))],
    'a JPEG whose bytes hold "12 0 obj"' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8\xFF\xE0".pdfNoise(300).'12 0 obj '.pdfNoise(300)."\xFF\xD9"))],
    'a font program' => [fn () => pdfWith(pdfStreamObject(4, '/Length1 40', "\x00\x01\x00\x00 7 0 obj << /S /Next >> endobj"))],
    'metadata' => [fn () => pdfWith(pdfStreamObject(4, '/Type /Metadata /Subtype /XML', "<x:xmpmeta>\n7 0 obj\n</x:xmpmeta>"))],
    'a colour profile' => [fn () => pdfWith(pdfStreamObject(4, '/N 3', "\x00\x00\x0C\x48 7 0 obj\x00acsp"))],
    'a calculator function' => [fn () => pdfWith(pdfStreamObject(4, '/FunctionType 4 /Domain [0 1] /Range [0 1]', '{ 7 0 obj }'))],
    'compressed page content whose raw bytes hold a header' => [fn () => pdfWith(pdfStreamObject(4, '/Filter /FlateDecode', (string) gzcompress("q\n7 0 obj\nQ", 0)))],
    'compressed page content whose raw bytes hold a trailer' => [fn () => pdfWith(pdfStreamObject(4, '/Filter /FlateDecode', (string) gzcompress("q\ntrailer\n<< /Root 9 0 R >>\nQ", 0)))],
    'raw bytes holding an xref table' => [fn () => pdfWith(pdfStreamObject(4, '/Filter /FlateDecode', (string) gzcompress("q\nxref\n0 1\n0000000000 65535 f \nQ", 0)))],
    'raw bytes holding startxref' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8 startxref\n9\n"))],
    'trailer right after other image bytes' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8\xFF>trailer<< /Root 9 0 R >>"))],
    'an object stream whose raw bytes hold a header' => [fn () => pdfWith(pdfStreamObject(4, '/Type /ObjStm /N 1 /First 4 /Filter /FlateDecode',
        (string) gzcompress('5 0 << /T (x 9 0 obj y) >>', 0)))],
    'plain page content, header in a text string' => [fn () => pdfWith(pdfStreamObject(4, '', "BT (9 0 obj) Tj ET\n"))],
    'header with a comment between its numbers' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8 7 %c\n0 obj "))],
    'header after a percent sign' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8 1 % 7 0 obj "))],
    'header written with signs and decimals' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8 +7 -0 obj "))],
    'header glued to its keyword' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8 7 0obj<<"))],
    'number and generation 70,000 spaces apart, across reads' => [fn () => pdfWith(pdfImage(4, "\xFF\xD8 12".str_repeat(' ', 70_000)."0 obj\n"))],
]);

it('keeps stream bytes that hold no object syntax', function (): void {
    $pdf = pdfWith(
        pdfImage(4, "\xFF\xD8\xFF\xE0".pdfNoise(4000)."\xFF\xD9"),
        // Words and numbers that come close: "2 objectives", "obj" alone, "Xtrailer", "xrefs".
        pdfStreamObject(5, '/Type /Metadata /Subtype /XML', '<x>Study 2 objectives, 3 0 R, obj, Xtrailer, xrefs</x>'),
        pdfStreamObject(6, '/Filter /FlateDecode', (string) gzcompress('BT (Page 1 0 of 3) Tj ET', 0)),
    );

    expect(pdfCheck($pdf))->toBeNull();
});

it('finds a header split anywhere across two 64 KiB reads', function (int $shift): void {
    $image = fn (int $noise): string => pdfImage(4, "\xFF\xD8".str_repeat('.', $noise).'12 0 obj '.str_repeat('.', 70_000 - $noise));
    $headerAt = (int) strpos(pdfWith($image(0)), '12 0 obj ');
    // The header starts $shift bytes from the end of the first read.
    $pdf = pdfWith($image(65536 - $headerAt - 9 + $shift));

    expect(pdfCheck($pdf))->toBe('pdf_unreadable');
})->with(range(-4, 12));

it('refuses a header in stream data or a text whose parts stand apart by a byte only PDFium takes for space (review RW11-1KA2, n08)', function (string $space): void {
    $header = "\n9{$space}0{$space}obj";
    expect(pdfCheck(pdfWith(pdfImage(4, "\xFF\xD8\xFF{$header}\n<< /S /JavaScript >>\nendobj\n\xFF\xD9"))))->toBe('pdf_unreadable')
        ->and(pdfCheck(pdfWith(pdfImage(4, "\xFF\xD8\xFF{$header}{$space}<< /S /JavaScript >>"))))->toBe('pdf_unreadable')
        ->and(pdfCheck(pdfWith(pdfImage(4, "\xFF\xD8\xFF{$space}trailer{$space}<< /Root 9 0 R >>"))))->toBe('pdf_unreadable')
        ->and(pdfCheck(pdfWith("3 0 obj\n<< /Title (x{$header}\n<< /S /JavaScript >>\nendobj) >>\nendobj\n")))->toBe('pdf_unreadable');
})->with(['0x80' => "\x80", '0xFF' => "\xFF", 'a plain space' => ' ']);

it('refuses object syntax inside a text string or a comment, where a line-based repair finds it', function (string $object): void {
    expect(pdfCheck(pdfWith($object)))->toBe('pdf_unreadable');
})->with([
    'header in a literal string' => ["3 0 obj\n<< /Title (x\n9 0 obj\n<< /S /JavaScript /JS (app.alert\\(1\\)) >>\nendobj) >>\nendobj\n"],
    'header mid-line in a literal string' => ["3 0 obj\n<< /Title (see 9 0 obj [ /JavaScript ]) >>\nendobj\n"],
    'header in a hex string' => ["3 0 obj\n<< /Title < 9 0 obj [ /JavaScript ] > >>\nendobj\n"],
    'header in a comment' => ["3 0 obj\n<< /A 1 >> % 9 0 obj << /S /JavaScript >>\nendobj\n"],
    'trailer at a line start in a string' => ["3 0 obj\n<< /Title (x\ntrailer\n<< /Root 9 0 R /Encrypt 8 0 R >>) >>\nendobj\n"],
    'xref at a line start in a string' => ["3 0 obj\n<< /Title (x\n  xref\n0 1\n) >>\nendobj\n"],
    'trailer right after "<" in a string' => ["3 0 obj\n<< /Title (a <trailer << /Root 9 0 R >>) >>\nendobj\n"],
    'xref right after "endobj " in a string' => ["3 0 obj\n<< /Title (x endobj xref\n0 1) >>\nendobj\n"],
    'trailer at the start of a hex string' => ["3 0 obj\n<< /Title <trailer << /Root 9 0 R ] > >>\nendobj\n"],
    'trailer after "endobj " in a comment' => ["3 0 obj\n<< /A 1 >> % endobj trailer\nendobj\n"],
]);

it('refuses a startxref after the one this check reads: readers take the last one in the file', function (Closure $pdf): void {
    expect(pdfCheck($pdf()))->toBe('pdf_unreadable');
})->with([
    'in a comment after %%EOF' => [fn () => pdfWith()."% startxref\n9\n"],
    'glued to other bytes' => [fn () => pdfWith().'%xstartxref 9'],
]);

it('keeps text that only mentions the words', function (): void {
    $pdf = pdfWith("3 0 obj\n<< /Title (Movie trailer and xref notes: 2 objectives, 10 0 R, startxref) /Subject <FEFF0074> >>\n% a trailer note\nendobj\n");

    expect(pdfCheck($pdf))->toBeNull();
});

it('requires the /Root to be a catalog whose /Pages resolves to an object the check read', function (Closure $pdf): void {
    expect(pdfCheck($pdf()))->toBe('pdf_unreadable');
})->with([
    'no /Pages' => [fn () => pdfBuild([], catalog: '<< /Type /Catalog >>')],
    '/Pages null' => [fn () => pdfBuild([], catalog: '<< /Type /Catalog /Pages null >>')],
    '/Pages written inline' => [fn () => pdfBuild([], catalog: '<< /Type /Catalog /Pages << /Type /Pages /Kids [] /Count 0 >> >>')],
    '/Pages to a missing object' => [fn () => pdfBuild([], catalog: '<< /Type /Catalog /Pages 7 0 R >>')],
    '/Pages with another generation' => [fn () => pdfBuild([], catalog: '<< /Type /Catalog /Pages 2 1 R >>')],
    'not a catalog' => [fn () => pdfBuild([], catalog: '<< /Type /Font /Pages 2 0 R >>')],
    'no /Type' => [fn () => pdfBuild([], catalog: '<< /Pages 2 0 R >>')],
    'not a dictionary' => [fn () => pdfBuild([], catalog: '[ /Type /Catalog /Pages 2 0 R ]')],
    'a catalog in an object stream without /Pages' => [fn () => str_replace('/Root 1 0 R', '/Root 5 0 R', pdfWithXrefStream(object5: '<< /Type /Catalog >>'))],
]);

it('refuses object syntax whose brackets do not match: fail closed', function (string $value): void {
    expect(pdfCheck(pdfWith("3 0 obj\n{$value}\nendobj\n")))->toBe('pdf_unreadable');
})->with([
    'stray ]' => ['<< /A 1 >> ]'],
    'stray >>' => ['<< /A 1 >> >>'],
    'lone >' => ['<< /A 1 > >>'],
    'open brace' => ['<< /A { 1 } >>'],
    'close brace' => ['<< /A 1 } >>'],
    'stray )' => ['<< /A 1 ) >>'],
    '] closing a dictionary' => ['[ << /A 1 ] >>'],
    '>> closing an array' => ['<< /A [ 1 >> ]'],
    'never closed before endobj' => ['<< /A [ 1 ]'],
]);

it('refuses unmatched brackets inside an object stream and at the end of the file', function (string $pdf): void {
    expect(pdfCheck($pdf))->toBe('pdf_unreadable');
})->with([
    'object stream: ] in a dictionary' => [pdfWith(pdfStreamObject(4, '/Type /ObjStm /N 1 /First 4', '5 0 << /A 1 ] >>'))],
    'object stream: a brace' => [pdfWith(pdfStreamObject(4, '/Type /ObjStm /N 1 /First 4', '5 0 << /A { 1 } >>'))],
    'object stream: never closed' => [pdfWith(pdfStreamObject(4, '/Type /ObjStm /N 1 /First 4', '5 0 << /A [ 1 ]'))],
    'end of the file inside a dictionary' => [pdfWith()."<< /A 1\n"],
]);

it('keeps braces in page content, which is not object syntax', function (): void {
    expect(pdfCheck(pdfWith(pdfStreamObject(4, '', "q { 1 0 0 1 0 0 cm } Q\n"))))->toBeNull();
});

it('checks every string right after /URI or /Base, wherever it stands', function (string $pdf): void {
    expect(pdfCheck($pdf))->toBe('active_content');
})->with([
    'in an array' => [pdfWith("3 0 obj\n[ /URI (javascript:alert(1)) ]\nendobj\n")],
    'after a comment' => [pdfWith("3 0 obj\n[ /URI % note\n(javascript:alert(1)) ]\nendobj\n")],
    '/Base in an array' => [pdfWith("3 0 obj\n[ /Base <".bin2hex('javascript:x').'> ]'."\nendobj\n")],
    'in an object stream array' => [pdfWith(pdfStreamObject(4, '/Type /ObjStm /N 1 /First 4', '5 0 [ /URI (javascript:alert(1)) ]'))],
    'in page content' => [pdfWith(pdfStreamObject(4, '', "/URI (javascript:alert(1)) BMC EMC\n"))],
]);

/**
 * Objects 5 and 3 in object stream 4 (decoded $content, /N $n, /First $first), listed by the xref stream at indexes
 * 0 and 1; the catalog's OpenAction is object 3.
 */
function pdfTwoObjectStream(string $content, int $n = 2, int $first = 9): string
{
    return pdfWithXrefStream([3 => [2, 4, 1]], objStm: $content, objStmCounts: "/N {$n} /First {$first}",
        catalog: "1 0 obj\n<< /Type /Catalog /Pages 2 0 R /OpenAction 3 0 R >>\nendobj\n");
}

it('refuses an object stream whose header offsets do not start its objects one to one', function (string $content, int $first): void {
    expect(pdfCheck(pdfTwoObjectStream($content, first: $first)))->toBe('pdf_unreadable');
})->with([
    // Verifier round 5 repros: object 3 starts inside a string or a comment the token pass skipped as a whole.
    'offset into a string' => ['5 0 3 14 << /T (x) >> (<< /S /JavaScript /JS (app.alert\\(1\\)) >> 0 0)', 9],
    'offset into a comment' => ["5 0 3 14 << /T (x) >>\n%<< /S /JavaScript /JS (app.alert\\(1\\)) >>\n", 9],
    "offset into a dictionary's middle" => ['5 0 3 13 << /T (x) /A << /B 1 >> >> << /C 2 >>', 9],
    'offset into a hex string' => ['5 0 3 1 <3C3C> << /C 2 >>', 8],
    'offsets out of order' => ['5 11 3 0 << /A 1 >> << /B 2 >>', 9],
    'two entries on one offset' => ['5 0 3 0 << /A 1 >> << /B 2 >>', 8],
    'an extra value no entry lists' => ['5 0 3 11 << /A 1 >> << /B 2 >> << /S /Next >>', 9],
    'a value missing' => ['5 0 3 11 << /A 1 >>', 9],
    '/First inside a number' => ['5 0 3 11 << /A 1 >> << /B 2 >>', 7],
    '/First inside the first value' => ['5 0 3 11 << /A 1 >> << /B 2 >>', 10],
    'a header that is not only numbers' => ['5 0 3 /X 11 << /A 1 >> << /B 2 >>', 12],
]);

it('keeps object streams whose header offsets start their objects', function (string $content, int $first): void {
    expect(pdfCheck(pdfTwoObjectStream($content, first: $first)))->toBeNull();
})->with([
    'spaces between objects (MuPDF style)' => ['5 0 3 11 << /A 1 >> << /B 2 >>', 9],
    'line ends between objects' => ["5 0 3 11\n<< /A 1 >>\n<< /B 2 >>\n", 9],
    'numbers and arrays' => ['5 0 3 3 42 [1 2]', 8],
    'an offset on the space before its object' => ['5 0 3 10 << /A 1 >> << /B 2 >>', 9],
    'a reference as an object' => ['5 0 3 6 7 0 R << /B 2 >>', 8],
]);

it('returns a FileRefused the store can throw', function (): void {
    expect(PdfActiveContent::check(pdfBytesStream("%PDF-1.7\n<< /JS (x) >>")))->toBeInstanceOf(FileRefused::class);
});
