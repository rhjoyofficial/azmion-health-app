<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;

/** @return resource */
function pdfBytesStream(string $bytes)
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

/** A small PDF: one catalog object in plain text, then the given stream objects. */
function pdfWith(string ...$objects): string
{
    return "%PDF-1.7\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n".implode('', $objects)."trailer\n<< /Root 1 0 R >>\n%%EOF\n";
}

function pdfStreamObject(int $number, string $dict, string $data): string
{
    return "{$number} 0 obj\n<< {$dict} /Length ".strlen($data)." >>\nstream\n{$data}\nendstream\nendobj\n";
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
    'dictionary with a string that looks like its end' => ['/X (>> endobj 9 0 obj <<) /Type /ObjStm /N 1 /First 4 /Filter /FlateDecode', (string) gzcompress(OBJSTM_JS)],
]);

it('lets a normal compressed PDF through: page content, fonts, images, OpenAction to a link', function (): void {
    $pdf = pdfWith(
        "3 0 obj\n<< /OpenAction << /S /URI /URI (https://lab.example/report) >> /JSONData (x) >>\nendobj\n",
        pdfStreamObject(4, '/Filter /FlateDecode', (string) gzcompress("BT /F1 12 Tf 72 712 Td (HbA1c 8.1 percent) Tj ET\n")),
        pdfStreamObject(5, '/Type /ObjStm /N 1 /First 4 /Filter /FlateDecode', (string) gzcompress('6 0 << /Type /Font /BaseFont /Helvetica >>')),
        // A font program is binary: its decoded bytes are never read as names.
        pdfStreamObject(7, '/Length1 9 /Filter /FlateDecode', (string) gzcompress("\x00\x01/JS /AA \xFF")),
        pdfStreamObject(8, '/Type /XObject /Subtype /Image /Filter /DCTDecode', "\xFF\xD8\xFF/JS /AA ".random_bytes(64)),
        pdfStreamObject(9, '/Type /XObject /Subtype /Image /Filter /LZWDecode', random_bytes(64)),
        pdfStreamObject(10, '/Type /XRef /Filter /FlateDecode /DecodeParms << /Columns 5 /Predictor 12 >>', (string) gzcompress(random_bytes(40))),
    );

    expect(pdfCheck($pdf))->toBeNull();
});

it('reads strings and comments as wholes: a name written inside them is not a name', function (): void {
    $pdf = pdfWith("3 0 obj\n<< /Title (How to use /JS and /AA \\) safely \\(see (nested /Launch)\\)) >> % /JavaScript in a comment\nendobj\n");

    expect(pdfCheck($pdf))->toBeNull();
});

it('refuses, fails closed, what it cannot read', function (string $dict, string $data): void {
    expect(pdfCheck(pdfWith(pdfStreamObject(4, $dict, $data))))->toBe('pdf_unreadable');
})->with([
    'LZW object stream' => ['/Type /ObjStm /N 1 /First 4 /Filter /LZWDecode', 'compressed-by-lzw'],
    'filter chain on page content' => ['/Filter [/ASCII85Decode /FlateDecode]', 'Gar8O~>'],
    'unknown filter on page content' => ['/Filter /RunLengthDecode', 'x'],
    'image filter on an object stream' => ['/Type /ObjStm /N 1 /First 4 /Filter /DCTDecode', "\xFF\xD8\xFF"],
    'filter given by reference' => ['/Filter 9 0 R', 'x'],
    'broken flate data' => ['/Filter /FlateDecode', 'this is not zlib data at all'],
    'cut-off flate data' => ['/Filter /FlateDecode', substr((string) gzcompress(str_repeat('BT ET ', 5000)), 0, 40)],
    'key given twice' => ['/Filter /FlateDecode /Filter /LZWDecode', (string) gzcompress('BT ET')],
    'object stream with a predictor' => ['/Type /ObjStm /N 1 /Filter /FlateDecode /DecodeParms << /Predictor 12 >>', (string) gzcompress(OBJSTM_JS)],
]);

it('refuses a stream whose /Length disagrees with where it ends', function (): void {
    // A reader trusting /Length 2 would read the bytes after it as objects; this check would not have.
    $pdf = "%PDF-1.7\n4 0 obj\n<< /Length 2 >>\nstream\nab 5 0 obj << /S /Launch >> endobj\nendstream\nendobj\n%%EOF";

    expect(pdfCheck(str_replace('/Launch', '/Next', $pdf)))->toBe('pdf_unreadable');
});

it('refuses a stream that is never closed', function (): void {
    expect(pdfCheck("%PDF-1.7\n4 0 obj\n<< /Type /ObjStm /N 1 /First 4 >>\nstream\n".OBJSTM_JS))->toBe('pdf_unreadable');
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

it('returns a FileRefused the store can throw', function (): void {
    expect(PdfActiveContent::check(pdfBytesStream("%PDF-1.7\n<< /JS (x) >>")))->toBeInstanceOf(FileRefused::class);
});
