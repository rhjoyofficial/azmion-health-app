<?php

declare(strict_types=1);

use App\Core\Files\ContentType;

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

it('takes a file as PDF when only whitespace (or a UTF-8 BOM) comes before %PDF- in the first 1024 bytes', function (string $before): void {
    expect(ContentType::sniff($before.'%PDF-1.7'."\n1 0 obj"))->toBe('application/pdf');
})->with([
    'nothing' => [''],
    'spaces and line ends' => [" \r\n\t\f "],
    'utf-8 bom' => ["\xEF\xBB\xBF"],
    'bom then a new line' => ["\xEF\xBB\xBF\n"],
    'whitespace up to the limit' => [str_repeat(' ', 1024 - 5)],
]);

it('refuses a %PDF- marker with anything else before it (polyglot or reader differential)', function (string $before): void {
    expect(ContentType::sniff($before.'%PDF-1.7'."\n1 0 obj"))->toBeNull();
})->with([
    'junk' => ['junk '],
    'a NUL byte' => ["\x00"],
    'windows exe' => ["MZ\x90\x00"],
    'html' => ['<html>'],
    'postscript' => ["%!PS-Adobe-3.0\n"],
    'bom then junk' => ["\xEF\xBB\xBFx"],
    'bom after whitespace' => [" \xEF\xBB\xBF"],
]);

it('does not see a %PDF- marker that starts after the first 1024 bytes', function (): void {
    expect(ContentType::sniff(str_repeat(' ', 1020).'%PDF-1.7'))->toBeNull();
});

it('refuses a polyglot: another format with %PDF- in its first 1024 bytes', function (string $start): void {
    $head = $start.str_repeat("\x00", 300).'%PDF-1.7 1 0 obj << /JS (x) >>';

    expect(ContentType::sniff($start.str_repeat("\x00", 300)))->not->toBeNull()
        ->and(ContentType::sniff($head))->toBeNull();
})->with([
    'png' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR"],
    'jpeg' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF\x00"],
    'ogg' => ["OggS\x00\x02\x00\x00"],
    'heic' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic"],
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
]);
