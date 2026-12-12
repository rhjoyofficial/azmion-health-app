<?php

declare(strict_types=1);

use App\Core\Files\ContentType;
use App\Core\Files\PdfActiveContent;

/** @return resource */
function filesPdfStream(string $bytes)
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

it('reads the real type of each safe-list format from its first bytes', function (string $head, string $type): void {
    expect(ContentType::sniff($head))->toBe($type);
})->with([
    'jpeg' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF\x00", 'image/jpeg'],
    'png' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR", 'image/png'],
    'pdf' => ["%PDF-1.7\n%\xE2\xE3\xCF\xD3", 'application/pdf'],
    'ogg' => ["OggS\x00\x02\x00\x00", 'audio/ogg'],
    'aac adts' => ["\xFF\xF1\x50\x80\x02\x1F\xFC", 'audio/aac'],
    'heic' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic", 'image/heic'],
    'heif with heic among compatible brands' => ["\x00\x00\x00\x1CftypMif1\x00\x00\x00\x00mif1heicmiaf", 'image/heic'],
    'm4a' => ["\x00\x00\x00\x20ftypM4A \x00\x00\x02\x00M4A isommp42isom", 'audio/mp4'],
]);

it('knows nothing outside the safe list, whatever the name says', function (string $head): void {
    expect(ContentType::sniff($head))->toBeNull();
})->with([
    'windows exe' => ["MZ\x90\x00\x03\x00\x00\x00\x04\x00"],
    'elf' => ["\x7FELF\x02\x01\x01"],
    'html' => ['<!DOCTYPE html><script>alert(1)</script>'],
    'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>'],
    'zip' => ["PK\x03\x04\x14\x00"],
    'avif (iso media, not heic)' => ["\x00\x00\x00\x1Cftypavif\x00\x00\x00\x00avifmif1miaf"],
    'empty' => [''],
    'pdf marker not at the start' => [" %PDF-1.7\n"],
]);

it('finds active content in a PDF, also when a name is written with #xx escapes', function (string $pdf): void {
    expect(PdfActiveContent::found(filesPdfStream($pdf)))->toBeTrue();
})->with([
    'javascript' => ["%PDF-1.7\n1 0 obj << /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >> endobj\n%%EOF"],
    'escaped name' => ["%PDF-1.7\n1 0 obj << /S /J#61vaScript >> endobj\n%%EOF"],
    'embedded file' => ["%PDF-1.7\n1 0 obj << /Type /EmbeddedFile /Length 3 >> stream\nabc\nendstream endobj\n%%EOF"],
    'launch action' => ["%PDF-1.7\n1 0 obj << /S /Launch /F (cmd.exe) >> endobj\n%%EOF"],
]);

it('finds a name that sits across two 64 KiB reads', function (): void {
    $pdf = "%PDF-1.7\n".str_repeat('x', 65536 - 9 - 4).'/JavaScript'."\n%%EOF";

    expect(PdfActiveContent::found(filesPdfStream($pdf)))->toBeTrue();
});

it('lets a plain PDF through, including names that only start like an active one', function (): void {
    $pdf = "%PDF-1.7\n1 0 obj << /Type /Catalog /Pages 2 0 R /JSONData (x) /Font /Helvetica >> endobj\n%%EOF";

    expect(PdfActiveContent::found(filesPdfStream($pdf)))->toBeFalse();
});
