<?php

declare(strict_types=1);

use App\Core\Files\FilmBoxes;
use App\Core\Files\FilmRefused;
use App\Modules\Education\Support\FilmFolder;
use Illuminate\Support\Facades\File;
use Tests\Support\FilmFixtures;
use Tests\Support\VideoFixtures;

/*
 * PHP alone looks at what the cutter gives back (plan-WP-23 decisions 6 and 9): the cutter may have been taken over by the film it
 * read, and says `done` about anything. FilmBoxes reads the file, FilmFolder::take() fetches it without following anything.
 */

beforeEach(function (): void {
    VideoFixtures::boot();
    $this->private = sys_get_temp_dir().'/film-boxes-'.bin2hex(random_bytes(4));
    mkdir($this->private, 0700);
});

afterEach(function (): void {
    File::deleteDirectory(config()->string('core.films.folder'));
    File::deleteDirectory($this->private);
});

const FILM_BOXES_AVCC = 'moov/trak/mdia/minf/stbl/stsd/avc1/avcC';

function filmBoxesRead(string $film): FilmBoxes
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $film);

    return FilmBoxes::read($stream);
}

/** Where the box of this path begins in the film, for example moov/trak/mdia; the first of its kind, or the one of $number. */
function filmBoxesAt(string $film, string $path, int $number = 1): int
{
    // What stands in these in front of the boxes they hold.
    $front = ['stsd' => 8, 'avc1' => 78, 'mp4a' => 28];
    [$from, $to] = [0, strlen($film)];
    foreach (explode('/', $path) as $name) {
        for ($at = $from, $seen = 0; $at < $to; $at += unpack('N', $film, $at)[1]) {
            if (substr($film, $at + 4, 4) === $name && ++$seen === ($name === 'trak' ? $number : 1)) {
                [$found, $from, $to] = [$at, $at + 8 + ($front[$name] ?? 0), $at + unpack('N', $film, $at)[1]];

                continue 2;
            }
        }
        throw new RuntimeException("No box {$path} in the film.");
    }

    return $found;
}

/** Other bytes at a place inside of a box; $offset counts behind its name. */
function filmBoxesWrite(string $film, string $path, int $offset, string $bytes, int $number = 1): string
{
    return substr_replace($film, $bytes, filmBoxesAt($film, $path, $number) + 8 + $offset, strlen($bytes));
}

/** Every sample of this track lies $by bytes further behind. */
function filmBoxesShift(string $text, string $track, int $by, int $number = 1): string
{
    $list = filmBoxesAt($text, "{$track}/mdia/minf/stbl/stco", $number);
    for ($i = 0, $count = unpack('N', $text, $list + 12)[1]; $i < $count; $i++) {
        $at = $list + 16 + 4 * $i;
        $text = substr_replace($text, pack('N', unpack('N', $text, $at)[1] + $by), $at, 4);
    }

    return $text;
}

/** One more box at the end of `moov`; the places of all samples move with it, so that nothing else is wrong. */
function filmBoxesAdd(string $film, string $box): string
{
    $by = strlen($box);
    $film = filmBoxesShift(filmBoxesShift($film, 'moov/trak', $by), 'moov/trak', $by, 2);
    $box = str_contains($box, 'trak') ? filmBoxesShift($box, 'trak', $by) : $box;
    $moov = filmBoxesAt($film, 'moov');
    $size = unpack('N', $film, $moov)[1];

    return substr_replace(substr_replace($film, pack('N', $size + $by), $moov, 4), $box, $moov + $size, 0);
}

/** Another box in the place of this one, of any length: the boxes around it and the places of the samples go with it. */
function filmBoxesReplace(string $film, string $path, string $box, int $number = 1): string
{
    $by = strlen($box) - strlen(filmBoxesPart($film, $path, $number));
    if (str_starts_with($path, 'moov')) {
        $film = filmBoxesShift(filmBoxesShift($film, 'moov/trak', $by), 'moov/trak', $by, 2);
    }
    $at = filmBoxesAt($film, $path, $number);
    $film = substr_replace($film, $box, $at, unpack('N', $film, $at)[1]);
    for ($around = dirname($path); $around !== '.'; $around = dirname($around)) {
        $at = filmBoxesAt($film, $around, $number);
        $film = substr_replace($film, pack('N', unpack('N', $film, $at)[1] + $by), $at, 4);
    }

    return $film;
}

/** The same box with other bytes in it. */
function filmBoxesFill(string $film, string $path, string $body, int $number = 1): string
{
    return filmBoxesReplace($film, $path, pack('N', 8 + strlen($body)).basename($path).$body, $number);
}

/** What our cutter wrote into `avcC` of the small version: the box, one SPS, one PPS, and the kind of the colours. */
function filmBoxesParameters(string $sps = "\x67\x64\0\x1E+++", string $pps = "\x68+++", string $front = "\x01\x64\0\x1E\xFF\xE1", string $end = "\xFD\xF8\xF8\0"): string
{
    return $front.pack('n', strlen($sps)).$sps."\x01".pack('n', strlen($pps)).$pps.$end;
}

/** A whole box out of the film. */
function filmBoxesPart(string $film, string $path, int $number = 1): string
{
    $at = filmBoxesAt($film, $path, $number);

    return substr($film, $at, unpack('N', $film, $at)[1]);
}

it('reads both versions as the cutter made them', function (): void {
    $standard = filmBoxesRead(FilmFixtures::made('standard.mp4'));
    $low = filmBoxesRead(FilmFixtures::made('low.mp4'));

    expect([$standard->width, $standard->height, $standard->shortSide(), $standard->hasSound])->toBe([1280, 720, 720, true])
        ->and([$low->width, $low->height, $low->shortSide(), $low->hasSound])->toBe([640, 360, 360, true])
        ->and($standard->milliseconds)->toBe(6000)
        ->and($standard->keyGapMilliseconds)->toBe(2000)
        ->and($standard->bytes)->toBe(strlen(FilmFixtures::made('standard.mp4')));
});

it('still reads a film to which nothing but the place of its samples has changed', function (): void {
    // The tests below build on this helper: it breaks nothing by itself.
    expect(filmBoxesRead(filmBoxesAdd(FilmFixtures::made('low.mp4'), ''))->height)->toBe(360);
});

it('refuses everything else', function (Closure $change, string $rule): void {
    $film = $change(FilmFixtures::made('low.mp4'));

    expect(fn () => filmBoxesRead($film))->toThrow(FilmRefused::class, $rule);
})->with([
    'nothing' => [fn (): string => '', 'no pictures'],
    'a web page' => [fn (): string => '<!doctype html><title>film</title><script>alert(1)</script>', 'a box that is cut off'],
    'a page behind the name of a film' => [fn (string $film): string => filmBoxesPart($film, 'ftyp').'<html><script>alert(1)</script></html>', 'a box that is cut off'],
    'half a film' => [fn (string $film): string => substr($film, 0, intdiv(strlen($film), 2)), 'a box that is cut off'],
    'something behind the film' => [fn (string $film): string => $film.pack('N', 12).'uuidXXXX', 'something behind the pictures'],
    'the index at the end' => [fn (string $film): string => filmBoxesPart($film, 'ftyp').filmBoxesPart($film, 'mdat').filmBoxesPart($film, 'moov'), 'not in its place'],
    'a second picture track' => [fn (string $film): string => filmBoxesAdd($film, filmBoxesPart($film, 'moov/trak')), 'a second picture track'],
    'a second sound track' => [fn (string $film): string => filmBoxesAdd($film, filmBoxesPart($film, 'moov/trak', 2)), 'a second sound track'],
    'words about the film' => [fn (string $film): string => str_replace(pack('N', 8).'ilst', pack('N', 8)."\xA9nam", $film), 'words about the film'],
    'a second frame for words' => [fn (string $film): string => filmBoxesAdd($film, filmBoxesPart($film, 'moov/udta')), 'a box in moov'],
    'a track of text' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/hdlr', 8, 'text', 2), 'neither picture nor sound'],
    'a track with a name' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/hdlr', 24, 'Dr. Karim xx'), 'a track with a name'],
    'pictures in another file' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/dinf/dref', 16, "\0\0\0\0"), 'outside of the file'],
    'pictures of another kind' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/stbl/stsd', 12, 'hvc1'), 'not H.264'],
    'another profile' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/stbl/stsd', 8 + 8 + 78 + 8 + 1, chr(122)), 'not H.264 High'],
    'sound of another kind' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/stbl/stsd', 12, 'alac', 2), 'not AAC-LC'],
    'pictures that have to be turned' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/tkhd', 40, pack('N9', 0, 0x10000, 0, 0xFFFF0000, 0, 0, 0, 0, 0x40000000)), 'have to be turned'],
    'two sizes' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/tkhd', 76, pack('N', 1920 << 16)), 'two sizes'],
    'the time it was made' => [fn (string $film): string => filmBoxesWrite($film, 'moov/mvhd', 4, pack('N', 3_800_000_000)), 'a time of making'],
    'the time a track was made' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/tkhd', 4, pack('N', 3_800_000_000)), 'a time of making'],
    'a wrong length of the film' => [fn (string $film): string => filmBoxesWrite($film, 'moov/mvhd', 16, pack('N', 60 * unpack('N', $film, filmBoxesAt($film, 'moov/mvhd') + 20)[1])), 'different lengths'],
    'a wrong length of a track' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/mdhd', 16, pack('N', 60 * unpack('N', $film, filmBoxesAt($film, 'moov/trak/mdia/mdhd') + 20)[1])), 'not the one of its samples'],
    'no time at all' => [fn (string $film): string => filmBoxesWrite($film, 'moov/mvhd', 12, pack('N', 0)), 'without time'],
    'a length beyond all numbers' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/stbl/stts', 8, pack('N2', 0xFFFFFFFF, 0xFFFFFFFF)), 'too large'],
    'a sample outside of the pictures' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/stbl/stco', 8, pack('N', 0x7FFFFFFF)), 'outside of the pictures'],
    'a sample in the index' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/stbl/stco', 8, pack('N', 40)), 'outside of the pictures'],
    // All of one size, so no list has to be as long; the rest of the box becomes one that is passed over.
    'four billion samples' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/stbl/stsz', -8,
        pack('N', 20).'stsz'.pack('N3', 0, 1, 0xFFFFFFFF).pack('N', strlen(filmBoxesPart($film, 'moov/trak/mdia/minf/stbl/stsz')) - 20).'sdtp'), 'sizes without samples'],
    'a key picture that is not there' => [fn (string $film): string => filmBoxesWrite($film, 'moov/trak/mdia/minf/stbl/stss', 12, pack('N', 0xFFFFFF)), 'key picture'],
    'a box inside of itself without an end' => [fn (string $film): string => substr_replace($film, pack('N', 0), filmBoxesAt($film, 'moov/trak/mdia'), 4), 'a box that is cut off'],
]);

it('refuses other parameters of the pictures than our cutter writes', function (string $avcC, string $rule): void {
    $film = filmBoxesFill(FilmFixtures::made('low.mp4'), FILM_BOXES_AVCC, $avcC);

    expect(fn () => filmBoxesRead($film))->toThrow(FilmRefused::class, $rule);
})->with([
    'another version of the box' => [filmBoxesParameters(front: "\x02\x64\0\x1E\xFF\xE1"), 'the parameters'],
    'parts with a length of two bytes' => [filmBoxesParameters(front: "\x01\x64\0\x1E\xFD\xE1"), 'the parameters'],
    'two sets for the film' => [filmBoxesParameters(front: "\x01\x64\0\x1E\xFF\xE2"), 'the parameters'],
    'none' => [filmBoxesParameters(front: "\x01\x64\0\x1E\xFF\xE0"), 'the parameters'],
    'an empty set for the film' => [filmBoxesParameters(sps: ''), 'the parameters'],
    'another profile in the set than on the box' => [filmBoxesParameters(sps: "\x67\x7A\0\x1E+++"), 'the parameters'],
    'another level in the set than on the box' => [filmBoxesParameters(sps: "\x67\x64\0\x33+++"), 'the parameters'],
    'a set that is none' => [filmBoxesParameters(sps: "\x65\x64\0\x1E+++"), 'the parameters'],
    'a set for the pictures that is none' => [filmBoxesParameters(pps: "\x67+++"), 'the parameters'],
    'an empty set for the pictures' => [filmBoxesParameters(pps: ''), 'the parameters'],
    'something behind the sets' => [filmBoxesParameters(end: "<script>\xFD\xF8\xF8\0"), 'the parameters'],
    'a set that is longer than the box' => ["\x01\x64\0\x1E\xFF\xE1\xFF\xFF\x67\x64\0\x1E+++\xFD\xF8\xF8\0", 'too short'],
    'other colours' => [filmBoxesParameters(end: "\xFE\xF8\xF8\0"), 'High in 4:2:0'],
    'nothing at all' => ['', 'too short'],
]);

it('reads the level of the pictures, and takes our own parameters in another length', function (): void {
    $film = FilmFixtures::made('low.mp4');

    expect(filmBoxesRead($film)->level)->toBe(30)
        ->and(filmBoxesRead(FilmFixtures::made('standard.mp4'))->level)->toBe(31)
        ->and(filmBoxesRead(filmBoxesFill($film, FILM_BOXES_AVCC, filmBoxesParameters()))->level)->toBe(30);
});

/** A list that says which part of the track is shown: length, start, speed. */
function filmBoxesShown(int $length = 6000, int $start = 1024, int $speed = 0x10000, int $count = 1, int $version = 0): string
{
    return pack('N2', $version << 24, $count).($version === 0 ? pack('N2', $length, $start) : pack('J2', $length, $start)).pack('N', $speed);
}

it('refuses another part of a track than the whole', function (int $track, string $body): void {
    $film = filmBoxesFill(FilmFixtures::made('low.mp4'), 'moov/trak/edts/elst', $body, $track);

    expect(fn () => filmBoxesRead($film))->toThrow(FilmRefused::class, 'the part of the track that is shown');
})->with([1, 2])->with([
    'half of it' => [filmBoxesShown(length: 3000)],
    'more than there is' => [filmBoxesShown(length: 60_000)],
    'nothing of it' => [filmBoxesShown(length: 0)],
    'from the middle' => [filmBoxesShown(start: 100_000)],
    'an empty part in front' => [filmBoxesShown(start: 0xFFFFFFFF)],
    'standing still' => [filmBoxesShown(speed: 0)],
    'twice as fast' => [filmBoxesShown(speed: 0x20000)],
    'no entry' => [pack('N2', 0, 0)],
    'two entries' => [filmBoxesShown(count: 2).pack('N3', 6000, 1024, 0x10000)],
    'one entry that says it is two' => [filmBoxesShown(count: 2)],
    'something behind it' => [filmBoxesShown().'<script>'],
    'a version nobody knows' => [filmBoxesShown(version: 2)],
]);

it('reads the part that is shown in both ways of writing it', function (): void {
    expect(filmBoxesRead(filmBoxesFill(FilmFixtures::made('low.mp4'), 'moov/trak/edts/elst', filmBoxesShown(version: 1)))->milliseconds)->toBe(6000);
});

it('refuses a track that names another length than its samples have', function (int $track): void {
    $film = filmBoxesWrite(FilmFixtures::made('low.mp4'), 'moov/trak/tkhd', 20, pack('N', 60_000), $track);

    expect(fn () => filmBoxesRead($film))->toThrow(FilmRefused::class, 'a length that is not the one of its samples');
})->with([1, 2]);

it('refuses pictures that are shown at another time than ours', function (string $body): void {
    $film = filmBoxesFill(FilmFixtures::made('low.mp4'), 'moov/trak/mdia/minf/stbl/ctts', $body);

    expect(fn () => filmBoxesRead($film))->toThrow(FilmRefused::class, 'the list of the times of showing');
})->with([
    'none' => [pack('N2', 0, 0)],
    'fewer than there are samples' => [pack('N4', 0, 1, 149, 1024)],
    'more than there are samples' => [pack('N4', 0, 1, 151, 1024)],
    'an entry for no sample' => [pack('N6', 0, 2, 150, 1024, 0, 1024)],
    'fewer entries than it says' => [pack('N4', 0, 2, 150, 1024)],
    'more entries than it says' => [pack('N6', 0, 1, 150, 1024, 1, 1024)],
    'an hour later' => [pack('N4', 0, 1, 150, 3600 * 12800)],
    'before its time' => [pack('N4', 0x01000000, 1, 150, 0xFFFFFE00)],
]);

it('reads or refuses whatever stands in any box, and does nothing else', function (int $track): void {
    // The parser itself, without the net FilmResults holds under it.
    $film = FilmFixtures::made('low.mp4');
    $stbl = 'moov/trak/mdia/minf/stbl';
    $paths = ['ftyp', 'moov', 'mdat', 'moov/mvhd', 'moov/udta', 'moov/trak', 'moov/trak/tkhd', 'moov/trak/edts', 'moov/trak/edts/elst', 'moov/trak/mdia',
        'moov/trak/mdia/mdhd', 'moov/trak/mdia/hdlr', 'moov/trak/mdia/minf', 'moov/trak/mdia/minf/dinf', 'moov/trak/mdia/minf/dinf/dref', $stbl,
        "{$stbl}/stsd", "{$stbl}/stts", "{$stbl}/stsc", "{$stbl}/stsz", "{$stbl}/stco",
        ...($track === 1 ? ['moov/trak/mdia/minf/vmhd', "{$stbl}/stss", "{$stbl}/ctts", "{$stbl}/stsd/avc1", "{$stbl}/stsd/avc1/avcC", "{$stbl}/stsd/avc1/pasp"]
            : ['moov/trak/mdia/minf/smhd', "{$stbl}/stsd/mp4a", "{$stbl}/stsd/mp4a/esds", "{$stbl}/stsd/mp4a/btrt"])];
    $others = [];
    $tried = $read = 0;
    foreach ($paths as $path) {
        $box = filmBoxesPart($film, $path, $track);
        $body = substr($box, 8);
        $changed = ['empty' => '', 'half' => substr($body, 0, intdiv(strlen($body), 2)), 'one byte less' => substr($body, 0, -1), 'twice inside' => $body.$body];
        for ($length = 1; $length <= min(40, strlen($body) - 1); $length++) {
            $changed["{$length} bytes"] = substr($body, 0, $length);
        }
        foreach (["\0", "\x01", "\x7F", "\x80", "\xFF"] as $byte) {
            $changed['first byte '.bin2hex($byte)] = substr_replace($body, $byte, 0, 1);
            for ($at = 0; $at < min(40, strlen($body)); $at += 4) {
                $changed["four bytes at {$at} ".bin2hex($byte)] = substr_replace($body, str_repeat($byte, 4), $at, 4);
            }
        }
        $films = array_map(fn (string $body): string => filmBoxesFill($film, $path, $body, $track), $changed);
        $films['the box twice'] = filmBoxesReplace($film, $path, $box.$box, $track);
        foreach ($films as $change => $other) {
            $tried++;
            try {
                filmBoxesRead($other);
                $read++;
            } catch (FilmRefused) {
            } catch (Throwable $e) {
                $others[] = "{$path}, {$change}: ".$e::class.' '.$e->getMessage();
            }
        }
    }

    expect($others)->toBe([])
        ->and($tried)->toBeGreaterThan(1500)
        ->and($read)->toBeLessThan(intdiv($tried, 2));
})->with([1, 2]);

it('tells how long the longest way between two key pictures is', function (): void {
    $film = FilmFixtures::made('low.mp4');
    // The third key picture is taken away: "3" becomes the number of key pictures minus one.
    $list = filmBoxesAt($film, 'moov/trak/mdia/minf/stbl/stss');
    $count = unpack('N', $film, $list + 12)[1];
    expect($count)->toBe(3);
    $keys = unpack('N3', $film, $list + 16);
    $film = substr_replace($film, pack('N3', $keys[1], $keys[2], $keys[2] + 1), $list + 16, 12);

    expect(filmBoxesRead($film)->keyGapMilliseconds)->toBeGreaterThan(3900);
});

it('takes a plain file, once, and never more than the largest size', function (): void {
    file_put_contents(VideoFixtures::folder('out').'/low.mp4', str_repeat('x', 1000));
    $folder = app(FilmFolder::class);

    $copy = $folder->take('low_data', 1000, $this->private);
    // What the cutter does to its file afterwards changes nothing.
    file_put_contents(VideoFixtures::folder('out').'/low.mp4', 'another film');

    expect($copy)->toBe("{$this->private}/low_data")
        ->and(file_get_contents($copy))->toBe(str_repeat('x', 1000))
        ->and($folder->take('standard', 1000, $this->private))->toBeNull();

    file_put_contents(VideoFixtures::folder('out').'/cover.jpg', str_repeat('x', 5_000_000));
    expect($folder->take('cover', 1000, $this->private))->toBeNull()
        ->and((int) @filesize("{$this->private}/cover"))->toBeLessThanOrEqual(1001);
});

it('follows no link, waits for no pipe and takes no folder', function (Closure $lay): void {
    $secret = "{$this->private}/env";
    file_put_contents($secret, 'DB_PASSWORD=not-for-a-film');
    $lay(VideoFixtures::folder('out').'/standard.mp4', $secret);

    $began = hrtime(true);
    $copy = app(FilmFolder::class)->take('standard', 1_000_000, $this->private);

    expect($copy)->toBeNull()
        ->and(file_exists("{$this->private}/standard"))->toBeFalse()
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(5.0);
})->with([
    'a link' => [fn (string $path, string $secret) => symlink($secret, $path)],
    'a pipe' => [fn (string $path) => posix_mkfifo($path, 0666)],
    'a folder' => [fn (string $path) => mkdir($path)],
]);

it('follows no link and waits for no pipe when the file is exchanged after the look at its kind', function (Closure $lay): void {
    // dd is the second wall: the kind was looked at a moment before.
    $secret = "{$this->private}/env";
    file_put_contents($secret, 'DB_PASSWORD=not-for-a-film');
    $path = VideoFixtures::folder('out').'/standard.mp4';
    $lay($path, $secret);

    expect(app(FilmFolder::class)->copy($path, "{$this->private}/standard", 1_000_000))->toBeFalse()
        ->and((string) @file_get_contents("{$this->private}/standard"))->toBe('');
})->with([
    'a link' => [fn (string $path, string $secret) => symlink($secret, $path)],
    'a pipe' => [fn (string $path) => posix_mkfifo($path, 0666)],
]);

it('empties the folder without touching what a link points to, and leaves the sign that nothing is to do', function (): void {
    [$out, $in, $signs] = [VideoFixtures::folder('out'), VideoFixtures::folder('in'), VideoFixtures::folder('signs')];
    mkdir("{$this->private}/kept");
    file_put_contents("{$this->private}/kept/file", 'stays');
    symlink("{$this->private}/kept", "{$out}/link");
    mkdir("{$out}/deep/deeper", recursive: true);
    file_put_contents("{$out}/deep/deeper/-rf", 'x');
    file_put_contents("{$out}/-rf", 'x');
    foreach (["{$in}/go", "{$in}/order", "{$in}/film", "{$signs}/done", "{$signs}/started", "{$signs}/length"] as $path) {
        file_put_contents($path, 'x');
    }
    FilmFixtures::idle();

    expect(app(FilmFolder::class)->clear())->toBeTrue()
        ->and(app(FilmFolder::class)->clear())->toBeTrue()
        ->and(FilmFixtures::inFolder())->toBe([])
        ->and(file_exists("{$signs}/idle"))->toBeTrue()
        ->and(file_get_contents("{$this->private}/kept/file"))->toBe('stays');
});

it('touches nothing when the cutter left more names than a film makes', function (): void {
    file_put_contents(VideoFixtures::folder('in').'/go', '');
    for ($i = 0; $i <= 1000; $i++) {
        touch(VideoFixtures::folder('out')."/{$i}");
    }

    expect(app(FilmFolder::class)->clear())->toBeFalse()
        ->and(count(FilmFixtures::inFolder()))->toBe(1002);

    unlink(VideoFixtures::folder('out').'/7');
    expect(app(FilmFolder::class)->clear())->toBeTrue();
});
