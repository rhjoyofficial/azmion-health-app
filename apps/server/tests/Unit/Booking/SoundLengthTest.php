<?php

declare(strict_types=1);

use App\Modules\Booking\Support\SoundLength;

/*
 * How long is a recording (plan-WP-12 decision 24)? The file comes from a stranger's phone, so its length is counted from what
 * would be played, never taken from what a header says. What cannot be read to the end has no length (null) and is refused.
 */

function wp12a_c_sound(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__, 2)."/Fixtures/Sound/{$name}");
}

function wp12a_c_box(string $type, string $body = ''): string
{
    return pack('N', strlen($body) + 8).$type.$body;
}

/** The boxes before the first piece of sound. Every box can be replaced or left out ('' or null). */
function wp12a_c_moov(array $with = []): string
{
    $box = fn (string $name, string $body): string => array_key_exists($name, $with) ? (string) $with[$name] : wp12a_c_box($name, $body);
    $stbl = $box('stsd', pack('NN', 0, 1).wp12a_c_box('mp4a', str_repeat("\0", 28))).$box('stts', pack('NN', 0, 0));
    $mdia = $box('mdhd', pack('NNNNNN', 0, 0, 0, 48000, 48000 * 4, 0)).$box('hdlr', pack('NN', 0, 0).'soun'.str_repeat("\0", 13))
        .$box('minf', $box('stbl', $stbl));
    $trak = $box('trak', ($with['edts'] ?? '').$box('mdia', $mdia));

    // The header says 4 seconds, whatever follows.
    return $box('moov', $box('mvhd', pack('NNNNN', 0, 0, 0, 1000, 4000)).$trak.($with['second'] ?? '')
        .$box('mvex', $box('trex', pack('NNNNNN', 0, 1, 1, 1024, 0, 0))));
}

/** One piece: `moof` with $samples of $ticks each, and its `mdat`. */
function wp12a_c_piece(int $samples, ?int $ticks = 1024, int $start = 0, int $bytes = 80): string
{
    $trun = $ticks === null
        ? wp12a_c_box('trun', pack('NN', 0, $samples))
        : wp12a_c_box('trun', pack('NN', 0x100, $samples).str_repeat(pack('N', $ticks), $samples));
    $traf = wp12a_c_box('traf', wp12a_c_box('tfhd', pack('NN', 0x020000, 1)).wp12a_c_box('tfdt', pack('NN', 0, $start)).$trun);

    return wp12a_c_box('moof', wp12a_c_box('mfhd', pack('NN', 0, 1)).$traf).wp12a_c_box('mdat', str_repeat('x', $bytes * min($samples, 20000)));
}

function wp12a_c_mp4(string $rest, array $moov = []): string
{
    return wp12a_c_box('ftyp', 'isom'.pack('N', 512).'isomiso6').wp12a_c_moov($moov).$rest;
}

/** One OGG page. @param  list<string>  $packets  whole packets, each shorter than 255 bytes */
function wp12a_c_page(array $packets, int $granule, int $flags = 0, int $serial = 7): string
{
    return 'OggS'.pack('CC', 0, $flags).pack('P', $granule).pack('VVV', $serial, 0, 0).pack('C', count($packets))
        .implode('', array_map(fn (string $one): string => chr(strlen($one)), $packets)).implode('', $packets);
}

/** @param  list<string>  $pages */
function wp12a_c_ogg(array $pages): string
{
    return wp12a_c_page(['OpusHead'.pack('CCvVvC', 1, 1, 0, 48000, 0, 0)], 0, 2).wp12a_c_page(['OpusTags'.pack('VV', 0, 0)], 0).implode('', $pages);
}

/** An Opus packet of 60 ms (configuration 3, one frame). */
function wp12a_c_opus(): string
{
    return chr(3 << 3).str_repeat('x', 30);
}

function wp12a_c_adts(int $frames, int $size = 40): string
{
    return str_repeat("\xFF\xF1".chr(0x4C).chr(0x40 | ($size >> 11)).chr(($size >> 3) & 0xFF).chr((($size & 7) << 5) | 0x1F)."\xFC".str_repeat('x', $size - 7), $frames);
}

function wp12a_c_seconds(string $bytes): ?float
{
    $ms = SoundLength::milliseconds($bytes);

    return $ms === null ? null : $ms / 1000;
}

it('believes the pieces and not the header: 4 seconds said, 4 minutes sent', function (): void {
    $pieces = implode('', array_map(fn (int $at): string => wp12a_c_piece(47 * 5, 1024, $at * 47 * 5 * 1024), range(0, 47)));

    // 48 pieces of 235 samples of 1024 / 48000 seconds.
    expect(wp12a_c_seconds(wp12a_c_mp4($pieces)))->toBeGreaterThan(240.0)->toBeLessThan(241.0);
});

it('reads what real writers wrote', function (string $file, float $seconds): void {
    expect(wp12a_c_seconds(wp12a_c_sound($file)))->toBeGreaterThan($seconds - 0.06)->toBeLessThan($seconds + 0.06);
})->with([
    'Chrome, AAC in one piece' => ['chrome-aac.mp4', 1.514],
    'Chrome, AAC in slices of a second' => ['chrome-aac-slices.mp4', 1.620],
    'Chrome, Opus in MP4' => ['chrome-opus.mp4', 1.560],
    'a whole M4A without pieces' => ['tone.m4a', 1.536],
    'Opus in OGG' => ['tone-opus.ogg', 1.5],
    'plain AAC frames' => ['tone.aac', 1.536],
]);

it('adds the samples of the head and those of the pieces', function (): void {
    $stts = wp12a_c_box('stts', pack('NNNN', 0, 1, 94, 1024));

    expect(wp12a_c_seconds(wp12a_c_mp4(wp12a_c_piece(47), ['stts' => $stts])))->toBeGreaterThan(3.0)->toBeLessThan(3.02);
});

it('takes the length of a sample from the piece, else from the head of the piece, else from the file', function (): void {
    $piece = fn (string $tfhd): string => wp12a_c_box('moof', wp12a_c_box('traf', $tfhd.wp12a_c_box('trun', pack('NN', 0, 50)))).wp12a_c_box('mdat', str_repeat('x', 4000));

    expect(wp12a_c_seconds(wp12a_c_mp4($piece(wp12a_c_box('tfhd', pack('NN', 0, 1))))))->toBeGreaterThan(1.05)->toBeLessThan(1.08)
        ->and(wp12a_c_seconds(wp12a_c_mp4($piece(wp12a_c_box('tfhd', pack('NNN', 0x8, 1, 2880))))))->toBe(3.0)
        // With an address, a description and a length in it, in that order.
        ->and(wp12a_c_seconds(wp12a_c_mp4($piece(wp12a_c_box('tfhd', pack('NNJNN', 0xB, 1, 0, 1, 2880))))))->toBe(3.0);
});

it('counts a silence that a file jumps over: a player waits through it', function (): void {
    $jump = wp12a_c_piece(47).wp12a_c_piece(47, 1024, 48000 * 240);
    // A first piece that does not begin at zero is the clock of the phone, not a silence.
    $late = wp12a_c_piece(47, 1024, 48000 * 240);

    expect(wp12a_c_seconds(wp12a_c_mp4($jump)))->toBeGreaterThan(240.0)
        ->and(wp12a_c_seconds(wp12a_c_mp4($late)))->toBeLessThan(1.1);
});

it('is not fooled by a sample said to last nothing, or a clock that runs too fast', function (string $file): void {
    expect(SoundLength::milliseconds($file))->toBeNull();
})->with([
    'samples of no length' => fn (): string => wp12a_c_mp4(wp12a_c_piece(11250, 0)),
    'samples of a hundredth of what they hold' => fn (): string => wp12a_c_mp4(wp12a_c_piece(11250, 10)),
    'a clock of four thousand million ticks a second' => fn (): string => wp12a_c_mp4(wp12a_c_piece(11250), ['mdhd' => wp12a_c_box('mdhd', pack('NNNNNN', 0, 0, 0, 4294967295, 0, 0))]),
    'a clock that stands still' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47), ['mdhd' => wp12a_c_box('mdhd', pack('NNNNNN', 0, 0, 0, 0, 0, 0))]),
    'more bytes a second than any speech has' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47, 1024, 0, 20000)),
    'no sample at all' => fn (): string => wp12a_c_mp4(wp12a_c_piece(0)),
    'no sound bytes' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47, 1024, 0, 0)),
    'a list that plays one piece many times' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47), [
        'edts' => wp12a_c_box('edts', wp12a_c_box('elst', pack('NN', 0, 60).str_repeat(pack('NNN', 1000, 0, 65536), 60))),
    ]),
]);

it('refuses what is no plain recording', function (string $file): void {
    expect(SoundLength::milliseconds($file))->toBeNull();
})->with([
    'a film' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47), ['hdlr' => wp12a_c_box('hdlr', pack('NN', 0, 0).'vide'.str_repeat("\0", 13))]),
    'a film beside the sound' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47), ['second' => wp12a_c_box('trak', wp12a_c_box('mdia'))]),
    'a codec we do not know' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47), ['stsd' => wp12a_c_box('stsd', pack('NN', 0, 1).wp12a_c_box('avc1', str_repeat("\0", 28)))]),
    'two heads' => fn (): string => wp12a_c_mp4(wp12a_c_moov().wp12a_c_piece(47)),
    'two clocks' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47), ['mdhd' => str_repeat(wp12a_c_box('mdhd', pack('NNNNNN', 0, 0, 0, 48000, 0, 0)), 2)]),
    'pieces without a head' => fn (): string => wp12a_c_box('ftyp', 'isom'.pack('N', 512).'isomiso6').wp12a_c_piece(47),
    'the head only' => fn (): string => wp12a_c_mp4(''),
    'an OGG that is not Opus' => fn (): string => wp12a_c_page(["\x01vorbis".str_repeat("\0", 23)], 0, 2).wp12a_c_page([wp12a_c_opus()], 2880),
    'two streams in one OGG' => fn (): string => wp12a_c_ogg([wp12a_c_page([wp12a_c_opus()], 2880), wp12a_c_page(['OpusHead'.str_repeat("\0", 11)], 0, 2, 8)]),
    'a picture' => fn (): string => "\xFF\xD8\xFF\xE0".str_repeat('x', 100),
    'a web page' => fn (): string => '<html><script>alert(1)</script></html>',
    'WebM' => fn (): string => "\x1A\x45\xDF\xA3".str_repeat('x', 100),
    'nothing' => fn (): string => '',
]);

it('refuses a file that is cut off, wherever the cut is', function (string $name, int $wholes): void {
    $whole = wp12a_c_sound($name);
    $read = [];
    for ($end = 0; $end < strlen($whole); $end += $end < 1500 ? 1 : 97) {
        $ms = SoundLength::milliseconds(substr($whole, 0, $end));
        if ($ms !== null) {
            $read[$end] = $ms;
        }
    }
    // A cut between two frames of plain AAC, two pages or two pieces leaves a whole, shorter recording: never a longer one.
    expect(max([0, ...$read]))->toBeLessThanOrEqual((int) SoundLength::milliseconds($whole))
        ->and(count($read))->toBeLessThanOrEqual($wholes);
})->with([['chrome-aac.mp4', 0], ['tone.m4a', 0], ['chrome-aac-slices.mp4', 2], ['tone-opus.ogg', 2], ['tone.aac', 72]]);

it('does not trust the size of a box', function (string $file): void {
    expect(SoundLength::milliseconds($file))->toBeNull();
})->with([
    'none, inside another box' => fn (): string => wp12a_c_mp4(wp12a_c_box('moof', pack('N', 0).'traf'.str_repeat("\0", 40))),
    'smaller than its own head' => fn (): string => wp12a_c_mp4(pack('N', 4).'free'.wp12a_c_piece(47)),
    'beyond the file' => fn (): string => wp12a_c_mp4(pack('N', 4000000000).'mdat'.str_repeat('x', 100)),
    'beyond its parent' => fn (): string => wp12a_c_mp4(wp12a_c_box('moof', pack('N', 500).'traf'.str_repeat("\0", 40)).wp12a_c_box('mdat', str_repeat('x', 1000))),
    'in 64 bits, larger than any number' => fn (): string => wp12a_c_mp4(pack('N', 1).'free'.pack('J', -1).wp12a_c_piece(47)),
    'in 64 bits, smaller than its own head' => fn (): string => wp12a_c_mp4(pack('N', 1).'free'.pack('J', 8).wp12a_c_piece(47)),
    'in 64 bits, cut off' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47).pack('N', 1).'free'."\0\0"),
    'more samples than it has room for' => fn (): string => wp12a_c_mp4(wp12a_c_box('moof', wp12a_c_box('traf', wp12a_c_box('tfhd', pack('NN', 0, 1)).wp12a_c_box('trun', pack('NNN', 0x100, 4294967295, 1024)))).wp12a_c_box('mdat', 'x')),
    'more lengths than it has room for' => fn (): string => wp12a_c_mp4(wp12a_c_piece(47), ['stts' => wp12a_c_box('stts', pack('NNNN', 0, 4294967295, 1, 1024))]),
    'a head of a piece without its fields' => fn (): string => wp12a_c_mp4(wp12a_c_box('moof', wp12a_c_box('traf', wp12a_c_box('tfhd', pack('NN', 0x1F, 1)).wp12a_c_box('trun', pack('NN', 0, 50)))).wp12a_c_box('mdat', str_repeat('x', 100))),
]);

it('reads a box in 64 bits, and a last one that goes to the end of the file', function (): void {
    $sound = str_repeat('x', 47 * 80);
    $moof = substr(wp12a_c_piece(47, 1024, 0, 0), 0, -8);

    expect(wp12a_c_seconds(wp12a_c_mp4($moof.pack('N', 1).'mdat'.pack('J', strlen($sound) + 16).$sound)))->toBeGreaterThan(1.0)->toBeLessThan(1.01)
        ->and(wp12a_c_seconds(wp12a_c_mp4($moof.pack('N', 0).'mdat'.$sound)))->toBeGreaterThan(1.0)->toBeLessThan(1.01);
});

it('says "very long" and never a wrong number when the numbers overflow', function (): void {
    $most = wp12a_c_box('moof', wp12a_c_box('traf', wp12a_c_box('tfhd', pack('NNN', 0x8, 1, 4294967295)).wp12a_c_box('trun', pack('NN', 0, 4294967295)))).wp12a_c_box('mdat', 'x');
    $stts = wp12a_c_box('stts', pack('NN', 0, 3).str_repeat(pack('NN', 4294967295, 4294967295), 3));

    expect(SoundLength::milliseconds(wp12a_c_mp4($most)))->toBeGreaterThan(3_600_000)
        ->and(SoundLength::milliseconds(wp12a_c_mp4(wp12a_c_piece(47), ['stts' => $stts])))->toBeGreaterThan(3_600_000);
});

it('counts the packets of an OGG and not what its pages say', function (): void {
    $minutes = fn (int $said): string => wp12a_c_ogg(array_map(fn (int $page): string => wp12a_c_page(array_fill(0, 100, wp12a_c_opus()), $said), range(1, 40)));

    // 4,000 packets of 60 ms, said to be 4 seconds.
    expect(wp12a_c_seconds($minutes(48000 * 4)))->toBe(240.0)
        // And the other way round: a page that says more than it holds is played as long as it says.
        ->and(wp12a_c_seconds(wp12a_c_ogg([wp12a_c_page([wp12a_c_opus()], 2880), wp12a_c_page([wp12a_c_opus()], 48000 * 240)])))->toBeGreaterThan(239.0);
});

it('refuses an OGG whose packets or pages cannot be', function (string $file): void {
    expect(SoundLength::milliseconds($file))->toBeNull();
})->with([
    'a packet of more than 120 ms' => fn (): string => wp12a_c_ogg([wp12a_c_page([chr((3 << 3) | 3).chr(63).'xx'], 2880)]),
    'a packet of no frame' => fn (): string => wp12a_c_ogg([wp12a_c_page([chr((3 << 3) | 3).chr(0).'xx'], 2880)]),
    'a packet that ends before its count' => fn (): string => wp12a_c_ogg([wp12a_c_page([chr((3 << 3) | 3)], 2880)]),
    'a time before the beginning' => fn (): string => wp12a_c_ogg([wp12a_c_page([wp12a_c_opus()], -5)]),
    'no sound' => fn (): string => wp12a_c_ogg([]),
    'a second beginning' => fn (): string => wp12a_c_ogg([wp12a_c_page([wp12a_c_opus()], 2880, 2)]),
    'bytes between two pages' => fn (): string => wp12a_c_ogg([wp12a_c_page([wp12a_c_opus()], 2880).'x'.wp12a_c_page([wp12a_c_opus()], 5760)]),
]);

it('counts every frame of plain AAC, and refuses one that is no frame', function (): void {
    expect(wp12a_c_seconds(wp12a_c_adts(11250)))->toBe(240.0)
        ->and(SoundLength::milliseconds(wp12a_c_adts(3).'junk'))->toBeNull()
        // A frame that says it is shorter than its own head would be read for ever.
        ->and(SoundLength::milliseconds(wp12a_c_adts(3).str_replace(chr(40 >> 3), "\0", wp12a_c_adts(1))))->toBeNull();
});

it('stays quick and small, whatever the file', function (string $file): void {
    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $began = hrtime(true);
    SoundLength::milliseconds($file);

    expect((hrtime(true) - $began) / 1e9)->toBeLessThan(3.0)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(8 * 1048576);
})->with([
    'three megabytes of empty boxes' => fn (): string => wp12a_c_mp4(str_repeat(wp12a_c_box('free'), 390000)),
    'empty boxes inside a piece' => fn (): string => wp12a_c_mp4(wp12a_c_box('moof', str_repeat(wp12a_c_box('traf'), 390000))),
    'a hundred thousand boxes in one another' => function (): string {
        $deep = '';
        $size = 8 * 100000;
        for ($i = 0; $i < 100000; $i++, $size -= 8) {
            $deep .= pack('N', $size).($i % 2 === 0 ? 'moof' : 'traf');
        }

        return wp12a_c_mp4($deep);
    },
    'one piece of 700,000 samples' => fn (): string => wp12a_c_mp4(wp12a_c_box('moof', wp12a_c_box('traf', wp12a_c_box('tfhd', pack('NN', 0, 1)).wp12a_c_box('trun', pack('NN', 0x100, 700000).str_repeat(pack('N', 1024), 700000)))).wp12a_c_box('mdat', 'x')),
    'three megabytes of empty OGG pages' => fn (): string => wp12a_c_ogg([str_repeat(wp12a_c_page([], -1), 110000)]),
    'three megabytes of packets of nothing' => fn (): string => wp12a_c_ogg([str_repeat(wp12a_c_page(array_fill(0, 255, ''), -1), 11000)]),
    'three megabytes of the smallest frames' => fn (): string => wp12a_c_adts(420000, 7),
]);
