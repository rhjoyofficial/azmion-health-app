<?php

declare(strict_types=1);

use App\Core\Files\FilmType;

/*
 * What the first bytes of an upload say (plan-WP-23 decision 2): MP4 and MOV are films, a 3GP film of an old phone is told apart,
 * and everything else is no film. Only the box `ftyp` is read; what is really inside, the cutter finds out.
 */

/** @param list<string> $also */
function filmTypeHead(string $major, array $also = [], ?int $size = null): string
{
    $box = 'ftyp'.$major.pack('N', 512).implode('', $also);

    return pack('N', $size ?? strlen($box) + 4).$box.pack('N', 8).'free'.pack('N', 1000).'mdat'.str_repeat("\x00", 64);
}

it('knows a film by the kinds the phones and programs write', function (string $major, array $also): void {
    expect(FilmType::sniff(filmTypeHead($major, $also)))->toBe(FilmType::Film);
})->with([
    'Android and ffmpeg' => ['isom', ['isom', 'iso2', 'avc1', 'mp41']],
    'Android camera' => ['mp42', ['isom', 'mp42']],
    'Samsung, which names 3gp4 beside it' => ['isom', ['3gp4', 'isom']],
    'iPhone' => ['qt  ', ['qt  ']],
    'an iPhone film from the shop' => ['M4V ', ['M4V ', 'mp42', 'isom']],
    'in fragments' => ['iso5', ['iso6', 'mp41']],
    'a kind we do not know that says it is an MP4 too' => ['XAVC', ['XAVC', 'mp42']],
    'no other kinds named' => ['mp42', []],
]);

it('tells the film of an old phone apart', function (string $major): void {
    expect(FilmType::sniff(filmTypeHead($major, [$major, 'isom'])))->toBe(FilmType::OldPhone);
})->with(['3gp4', '3gp5', '3gp6', '3g2a', '3ge6']);

it('says no to everything else', function (string $head): void {
    expect(FilmType::sniff($head))->toBeNull();
})->with([
    'a PDF' => ["%PDF-1.7\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< >>\nendobj"],
    'a playlist, which would make a program fetch other files' => ["#EXTM3U\n#EXT-X-TARGETDURATION:10\nfile:///etc/passwd\n"],
    'a list of files for ffmpeg' => ["ffconcat version 1.0\nfile /etc/passwd\n"],
    'a WebM' => ["\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01webm".str_repeat("\x00", 40)],
    'an AVI' => ['RIFF'.pack('V', 1000).'AVI LIST'.str_repeat("\x00", 40)],
    'an MP3' => ["ID3\x04\x00".str_repeat("\x00", 40)],
    'a sound file' => [filmTypeHead('M4A ', ['M4A ', 'mp42', 'isom'])],
    'an audio book' => [filmTypeHead('M4B ', ['mp42', 'isom'])],
    'a photo of an iPhone' => [filmTypeHead('heic', ['mif1', 'heic', 'isom'])],
    'an AVIF picture' => [filmTypeHead('avif', ['mif1', 'miaf'])],
    'a kind we do not know' => [filmTypeHead('XXXX', ['YYYY'])],
    'nothing' => [''],
    'zeros' => [str_repeat("\x00", 200)],
    'a web page' => ['<!doctype html><title>ftypisom</title>'],
]);

it('says no to a broken first box', function (string $head): void {
    expect(FilmType::sniff($head))->toBeNull();
})->with([
    'cut off in the middle' => [substr(filmTypeHead('isom', ['iso2', 'mp41']), 0, 14)],
    'longer than what came' => [filmTypeHead('isom', ['mp41'], 400)],
    'too short' => [filmTypeHead('isom', ['mp41'], 12)],
    'no size' => [filmTypeHead('isom', ['mp41'], 0)],
    'an odd size' => [filmTypeHead('isom', ['mp41'], 21)],
    'larger than such a box ever is' => [pack('N', 4096).'ftypisom'.str_repeat('isom', 1022)],
]);
