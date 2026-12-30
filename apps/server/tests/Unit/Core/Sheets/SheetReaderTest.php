<?php

declare(strict_types=1);

use App\Core\Sheets\SafeCell;
use App\Core\Sheets\SheetReader;
use App\Core\Sheets\SheetRefused;
use Tests\Support\SheetFixtures as Sheets;

/* A table from outside is text and nothing else (plan-WP-13 decision 43): no formula, no entity, no file that grows while it is unpacked. */

function sheet13_read(string $path): array
{
    return iterator_to_array((new SheetReader)->lines($path));
}

function sheet13_refused(string $path): string
{
    try {
        sheet13_read($path);
    } catch (SheetRefused $refused) {
        return $refused->reason;
    }

    return 'it was read';
}

it('reads CSV with any usual separator, a mark at the start and an empty line', function (string $separator): void {
    $path = Sheets::file("\xEF\xBB\xBF".implode("\n", [implode($separator, ['No', ' Amount ']), '', implode($separator, ['T-1', '"1,250.50"'])]));

    expect(sheet13_read($path))->toBe([1 => ['No', 'Amount'], 2 => [''], 3 => ['T-1', '1,250.50']]);
})->with([',', ';', "\t"]);

it('reads the first page of an XLSX, gaps and numbers as a person sees them', function (): void {
    $path = Sheets::xlsx([['No', 'Bangla নাম'], ['T-1', 499.99000000000001], ['T-2', -500]]);

    expect(sheet13_read($path))->toBe([1 => ['No', 'Bangla নাম'], 2 => ['T-1', '499.99'], 3 => ['T-2', '-500']]);
});

it('never works a formula out: its text comes', function (): void {
    expect(sheet13_read(Sheets::xlsx([['=1+1']])))->toBe([1 => ['=1+1']]);
});

it('refuses what is no table', function (string $text): void {
    expect(sheet13_refused(Sheets::file($text)))->toBe(SheetRefused::NOT_A_SHEET);
})->with(['nothing' => '', 'a picture' => "\x89PNG\r\n\x1a\n\0\0\0", 'a PDF' => '%PDF-1.7 text', 'half a zip' => "PK\x03\x04 broken", 'other letters than UTF-8' => "a,b\n\xE9,1"]);

it('refuses a packed file that is no XLSX', function (): void {
    expect(sheet13_refused(Sheets::zip(['readme.txt' => 'hello'])))->toBe(SheetRefused::NOT_A_SHEET);
});

it('stops a file that unpacks into more than it may, whatever it says of itself', function (): void {
    $path = Sheets::xlsx([['No']], ['xl/sharedStrings.xml' => str_repeat(' ', 61 * 1024 * 1024)]);

    expect(filesize($path))->toBeLessThan(SheetReader::MAX_BYTES)->and(sheet13_refused($path))->toBe(SheetRefused::TOO_BIG);
});

it('refuses a file that is too large, too long or too wide', function (string $text): void {
    expect(sheet13_refused(Sheets::file($text)))->toBe(SheetRefused::TOO_BIG);
})->with([
    'bytes' => fn (): string => str_repeat('a', SheetReader::MAX_BYTES + 1),
    'lines' => fn (): string => str_repeat("a,b\n", SheetReader::MAX_LINES + 1),
    'columns' => fn (): string => str_repeat(',', 100),
]);

it('refuses a document type of its own, so no entity is ever read', function (string $part): void {
    $secret = Sheets::file('SECRET-OF-THE-SERVER');
    $path = Sheets::xlsx([['No']], [$part => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY s SYSTEM "file://'.$secret.'">]><sst><si><t>&s;</t></si></sst>']);

    expect(sheet13_refused($path))->toBe(SheetRefused::HOSTILE);
})->with(['xl/sharedStrings.xml', 'xl/worksheets/sheet1.xml']);

it('puts a quote mark before a cell of ours that looks like a formula, and not before a number', function (string $text, string $safe): void {
    expect(SafeCell::of($text))->toBe($safe);
})->with([['=1+1', "'=1+1"], ['+88017', "'+88017"], ['@cmd', "'@cmd"], ['-2+3', "'-2+3"], ["\tx", "'\tx"], ['-500', '-500'], ['-500.25', '-500.25'], ['Rahim', 'Rahim']]);
