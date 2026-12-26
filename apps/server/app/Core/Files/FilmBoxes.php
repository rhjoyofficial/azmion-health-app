<?php

declare(strict_types=1);

namespace App\Core\Files;

use Error;
use ErrorException;

/**
 * Reads the boxes of an MP4 we are about to give to people (plan-WP-23 decision 9), without ffmpeg: the program that made the file may
 * have been taken over by the film it read. Believed is only what our own cutter writes, and nothing beside it:
 *  - `ftyp`, `moov`, then `mdat`, each once; a box we do not know is a refusal, never passed over;
 *  - one picture track (`avc1`, H.264 High, 8 bit 4:2:0) and at most one sound track (`mp4a`, AAC-LC), in the file itself, not turned
 *    by a matrix;
 *  - every sample lies inside `mdat`, and every length a track names is the length of its samples; the whole track is shown, from its
 *    first picture on, at its own speed;
 *  - no name, no place, no time of making.
 *
 * It says what is in the file; whether length, size and level are the ones of this film is asked by the caller. The pictures themselves
 * are not decoded: sets of parameters can stand among them too, so reading the first set to its end would promise more than it holds.
 *
 * @phpstan-type Box array{type: string, from: int, to: int}
 */
final readonly class FilmBoxes
{
    /** The index of a film of an hour has about 3 MB. */
    private const int MAX_INDEX = 8 * 1024 ** 2;

    /** Our films have a steady pace, so a track names one or two of them. */
    private const int MAX_PACES = 10_000;

    private const int MAX_BOXES = 100;

    /** How far a track may name another length than its samples have. */
    private const int LENGTH_MAY_DIFFER_MS = 1000;

    /** Our cutter puts at most three pictures between two others, so a track begins at most two pictures late; a sound track one part. */
    private const int MAX_START = 3;

    /** H.264 never holds back more pictures than this. */
    private const int MAX_HELD_BACK = 16;

    /** box => the boxes that may stand in it: "1" exactly once, "?" at most once */
    private const array INSIDE = [
        'moov' => ['mvhd' => '1', 'trak' => '*', 'udta' => '?'],
        'trak' => ['tkhd' => '1', 'edts' => '?', 'mdia' => '1'],
        'edts' => ['elst' => '1'],
        'mdia' => ['mdhd' => '1', 'hdlr' => '1', 'minf' => '1'],
        'minf' => ['vmhd' => '?', 'smhd' => '?', 'dinf' => '1', 'stbl' => '1'],
        'dinf' => ['dref' => '1'],
        'stbl' => ['stsd' => '1', 'stts' => '1', 'stss' => '?', 'ctts' => '?', 'stsc' => '1', 'stsz' => '1', 'stco' => '?', 'co64' => '?',
            'sgpd' => '?', 'sbgp' => '?', 'sdtp' => '?'],
        'avc1' => ['avcC' => '1', 'pasp' => '?', 'colr' => '?', 'btrt' => '?'],
        'mp4a' => ['esds' => '1', 'btrt' => '?'],
    ];

    /** The matrix that turns nothing. */
    private const string UPRIGHT = '000100000000000000000000000000000001000000000000000000000000000040000000';

    /** What ffmpeg calls a track when it knows no name. */
    private const array TRACK_NAMES = ['vide' => 'VideoHandler', 'soun' => 'SoundHandler'];

    /** What ffmpeg writes about a film of which it is to say nothing: the frame for words, and no word in it. */
    private const string NO_WORDS = '000000356d657461000000000000002168646c7200000000000000006d6469726170706c00000000000000000000000008696c7374';

    private function __construct(
        public int $width,
        public int $height,
        public int $milliseconds,
        public bool $hasSound,
        /** The longest time from one key picture to the next, or to the end. */
        public int $keyGapMilliseconds,
        public int $bytes,
        /** The level of H.264 times ten: what a player needs to be able to do. */
        public int $level,
    ) {}

    public function shortSide(): int
    {
        return min($this->width, $this->height);
    }

    public function longSide(): int
    {
        return max($this->width, $this->height);
    }

    /**
     * @param  resource  $stream  a file, read from its beginning
     *
     * @throws FilmRefused
     * @throws Error|ErrorException of PHP, for a form nobody thought of here; whoever calls this makes a refusal of it (FilmResults)
     */
    public static function read($stream): self
    {
        $size = (int) (fstat($stream)['size'] ?? 0);
        [$index, $data] = self::outerBoxes($stream, $size);

        $moov = self::children($index, 'moov', 0, strlen($index));
        self::must(! isset($moov['udta']) || bin2hex(self::body($index, $moov['udta'][0])) === self::NO_WORDS, 'words about the film');
        $second = self::scale($index, $moov['mvhd'][0]);
        $film = self::length($index, $moov['mvhd'][0]);
        $picture = $sound = null;
        foreach ($moov['trak'] ?? [] as $track) {
            $track = self::track($index, $track, $data, $second);
            if ($track['kind'] === 'vide') {
                self::must($picture === null, 'a second picture track');
                $picture = $track;
            } else {
                self::must($sound === null, 'a second sound track');
                $sound = $track;
            }
        }
        self::must($picture !== null, 'no picture track');
        self::must(self::isAbout($film, $picture['ms']) && ($sound === null || self::isAbout($film, $sound['ms'])), 'tracks of different lengths');

        return new self($picture['width'], $picture['height'], $picture['ms'], $sound !== null, $picture['gap'], $size, $picture['level']);
    }

    /**
     * The boxes of the file itself.
     *
     * @param  resource  $stream
     * @return array{string, Box} what stands in `moov`, and where `mdat` lies
     */
    private static function outerBoxes($stream, int $size): array
    {
        $order = [];
        $index = '';
        $data = null;
        for ($at = 0; $at < $size;) {
            self::must(count($order) < 5 && $data === null, 'something behind the pictures');
            $head = self::bytes($stream, $at, min(16, $size - $at));
            [$type, $body, $end] = self::head($head, 0, $at, $size);
            $isInItsPlace = match ($type) {
                'ftyp' => $end - $body <= 256 && $order === [],
                'moov' => $end - $body <= self::MAX_INDEX && $order === ['ftyp'],
                'free' => $end === $body && $order === ['ftyp', 'moov'],
                'mdat' => in_array('moov', $order, true),
                default => false,
            };
            self::must($isInItsPlace, 'a box that is not known or not in its place');
            if ($type === 'moov') {
                $index = self::bytes($stream, $body, $end - $body);
            } elseif ($type === 'mdat') {
                $data = ['type' => 'mdat', 'from' => $body, 'to' => $end];
            }
            $order[] = $type;
            $at = $end;
        }
        self::must($data !== null, 'no pictures');

        return [$index, $data];
    }

    /**
     * @param  Box  $track
     * @param  Box  $data
     * @param  int  $second  the units a second in which the film, and not the track, counts
     * @return array{kind: string, ms: int, width: int, height: int, gap: int, level: int}
     */
    private static function track(string $index, array $track, array $data, int $second): array
    {
        $trak = self::children($index, 'trak', $track['from'], $track['to']);
        $mdia = self::children($index, 'mdia', $trak['mdia'][0]['from'], $trak['mdia'][0]['to']);
        $minf = self::children($index, 'minf', $mdia['minf'][0]['from'], $mdia['minf'][0]['to']);
        $dinf = self::children($index, 'dinf', $minf['dinf'][0]['from'], $minf['dinf'][0]['to']);
        $stbl = self::children($index, 'stbl', $minf['stbl'][0]['from'], $minf['stbl'][0]['to']);

        $place = self::body($index, $trak['tkhd'][0]);
        self::must(strlen($place) === 84 && $place[0] === "\0" && trim(substr($place, 4, 8), "\0") === '', 'a time of making');
        $handler = self::body($index, $mdia['hdlr'][0]);
        $kind = substr($handler, 8, 4);
        self::must(isset(self::TRACK_NAMES[$kind]), 'a track that is neither picture nor sound');
        self::must(rtrim(substr($handler, 24), "\0") === self::TRACK_NAMES[$kind], 'a track with a name');
        // One entry, "url ", with the flag "in this file" and no address.
        self::must(bin2hex(self::body($index, $dinf['dref'][0])) === '00000000'.'00000001'.'0000000c'.bin2hex('url ').'00000001', 'pictures outside of the file');

        $scale = self::scale($index, $mdia['mdhd'][0]);
        $times = self::pairs(self::body($index, $stbl['stts'][0]));
        $units = 0;
        foreach ($times as [$samples, $each]) {
            // Compared before it is used: a lie would leave the whole numbers.
            self::must($samples * $each < 2 ** 40 && $units < 2 ** 40, 'a number that is too large');
            $units += $samples * $each;
        }
        $ms = intdiv($units * 1000, $scale);
        self::must(abs(self::length($index, $mdia['mdhd'][0]) - $ms) <= 100, 'a length that is not the one of its samples');
        self::must(self::isAbout(intdiv(self::number($place, 20) * 1000, $second), $ms), 'a length that is not the one of its samples');
        $samples = self::samples($index, $stbl, $data);
        self::must($samples === array_sum(array_column($times, 0)), 'samples without a time');
        $longest = max(0, ...array_column($times, 1));
        if (isset($trak['edts'])) {
            $edts = self::children($index, 'edts', $trak['edts'][0]['from'], $trak['edts'][0]['to']);
            self::must(self::isWhole(self::body($index, $edts['elst'][0]), $second, $ms, $longest), 'the part of the track that is shown');
        }
        if (isset($stbl['ctts'])) {
            self::must(self::isShownInTime(self::body($index, $stbl['ctts'][0]), $samples, $longest), 'the list of the times of showing');
        }

        $entry = self::body($index, $stbl['stsd'][0]);
        self::must(self::number($entry, 0) === 0 && self::number($entry, 4) === 1, 'more than one kind of samples');
        [$type, $from, $to] = self::head($entry, 8, 8, strlen($entry));
        self::must($to === strlen($entry), 'something behind the kind of the samples');
        if ($kind === 'soun') {
            self::must($type === 'mp4a' && self::isAacLc($entry, $from, $to), 'sound that is not AAC-LC');

            return ['kind' => $kind, 'ms' => $ms, 'width' => 0, 'height' => 0, 'gap' => 0, 'level' => 0];
        }

        self::must($type === 'avc1', 'pictures that are not H.264');
        self::must(isset($stbl['stss']), 'no list of the key pictures');
        $parts = self::children($entry, 'avc1', $from + 78, $to);
        $level = self::level(self::body($entry, $parts['avcC'][0]));
        $width = self::number($entry, $from + 24, 2);
        $height = self::number($entry, $from + 26, 2);

        self::must(bin2hex(substr($place, 40, 36)) === self::UPRIGHT, 'pictures that have to be turned');
        self::must(self::number($place, 76) === $width << 16 && self::number($place, 80) === $height << 16 && $width > 0 && $height > 0, 'two sizes');

        return ['kind' => $kind, 'ms' => $ms, 'width' => $width, 'height' => $height, 'level' => $level,
            'gap' => intdiv(self::longestGap($times, self::body($index, $stbl['stss'][0])) * 1000, $scale)];
    }

    /**
     * ISO 14496-15: `avcC`, one set of parameters for the film (SPS) and one for the pictures (PPS), to the last byte.
     *
     * @return int the level
     */
    private static function level(string $avcC): int
    {
        $film = self::number($avcC, 6, 2);
        $pictures = self::number($avcC, 9 + $film, 2);
        // Profile 100 is High; behind the sets stand 4:2:0 and 8 bits, twice, and no set of any other kind.
        self::must($avcC[1] === "\x64" && substr($avcC, -4) === "\xFD\xF8\xF8\0", 'pictures that are not H.264 High in 4:2:0');
        // Version 1; parts with a length of four bytes; one SPS that says the same profile and level as the box; one PPS.
        $isOurs = strlen($avcC) === 15 + $film + $pictures && $avcC[0] === "\x01" && $avcC[4] === "\xFF" && $avcC[5] === "\xE1" && $film > 4 && substr($avcC, 8, 4) === "\x67".substr($avcC, 1, 3)
            && $avcC[8 + $film] === "\x01" && $pictures > 1 && $avcC[11 + $film] === "\x68";
        self::must($isOurs, 'the parameters of the pictures');

        return ord($avcC[3]);
    }

    /** `elst`: one part, the whole track, at its own speed. $longest is the length of the longest sample. */
    private static function isWhole(string $body, int $second, int $ms, int $longest): bool
    {
        $wide = ord($body[0] ?? "\2");
        if ($wide > 1 || strlen($body) !== 12 + (8 << $wide) || self::number($body, 4) !== 1) {
            return false;
        }
        $bytes = 4 << $wide;
        // An empty part in front is written as the start -1, which is a very large number here.
        $start = substr($body, 8 + $bytes, $bytes) === str_repeat("\xFF", $bytes) ? PHP_INT_MAX : self::number($body, 8 + $bytes, $bytes);

        return self::isAbout(intdiv(self::number($body, 8, $bytes) * 1000, $second), $ms)
            && $start <= self::MAX_START * $longest && substr($body, -4) === "\0\x01\0\0";
    }

    /** `ctts`: how much later than it is read each picture is shown. Counted without a list of it: it may have a million entries. */
    private static function isShownInTime(string $body, int $samples, int $longest): bool
    {
        $entries = self::number($body, 4);
        if ($body[0] !== "\0" || strlen($body) !== 8 + 8 * $entries) {
            return false;
        }
        for ($i = $sum = 0; $i < $entries; $i++) {
            $many = self::number($body, 8 + 8 * $i);
            if ($many === 0 || self::number($body, 12 + 8 * $i) > self::MAX_HELD_BACK * $longest) {
                return false;
            }
            $sum += $many;
        }

        return $sum === $samples;
    }

    private static function isAbout(int $named, int $ms): bool
    {
        return abs($named - $ms) <= self::LENGTH_MAY_DIFFER_MS;
    }

    /**
     * Follows every sample to its place in the file.
     *
     * @param  array<string, list<Box>>  $stbl
     * @param  Box  $data
     * @return int how many samples there are
     */
    private static function samples(string $index, array $stbl, array $data): int
    {
        $sizes = self::body($index, $stbl['stsz'][0]);
        $same = self::number($sizes, 4);
        $count = self::number($sizes, 8);
        self::must($count > 0 && strlen($sizes) === 12 + ($same === 0 ? 4 * $count : 0), 'the list of the sizes');

        self::must(isset($stbl['stco']) !== isset($stbl['co64']), 'the list of the places');
        $width = isset($stbl['stco']) ? 4 : 8;
        $places = self::body($index, ($stbl['stco'] ?? $stbl['co64'])[0]);
        $chunks = self::number($places, 4);
        self::must(strlen($places) === 8 + $width * $chunks, 'the list of the places');

        $runs = self::body($index, $stbl['stsc'][0]);
        $entries = self::number($runs, 4);
        self::must($entries > 0 && strlen($runs) === 8 + 12 * $entries && self::number($runs, 8) === 1, 'the list of the parts');

        $sample = 0;
        for ($entry = 0; $entry < $entries; $entry++) {
            $first = self::number($runs, 8 + 12 * $entry);
            $next = $entry + 1 < $entries ? self::number($runs, 20 + 12 * $entry) : $chunks + 1;
            $perChunk = self::number($runs, 12 + 12 * $entry);
            self::must($next > $first && $next <= $chunks + 1 && $perChunk > 0 && self::number($runs, 16 + 12 * $entry) === 1, 'the list of the parts');
            for ($chunk = $first; $chunk < $next; $chunk++) {
                self::must($sample + $perChunk <= $count, 'more samples than sizes');
                $from = self::number($places, 8 + $width * ($chunk - 1), $width);
                $bytes = $same * $perChunk;
                for ($i = $sample; $same === 0 && $i < $sample + $perChunk; $i++) {
                    $bytes += self::number($sizes, 12 + 4 * $i);
                }
                $sample += $perChunk;
                self::must($from >= $data['from'] && $bytes <= $data['to'] - $from, 'a sample outside of the pictures');
            }
        }
        self::must($sample === $count, 'sizes without samples');

        return $count;
    }

    /** @param  list<array{int, int}>  $times */
    private static function longestGap(array $times, string $keys): int
    {
        $count = self::number($keys, 4);
        self::must($count > 0 && strlen($keys) === 8 + 4 * $count && self::number($keys, 8) === 1, 'the list of the key pictures');

        $longest = $at = $sample = $last = 0;
        $key = 1;
        foreach ($times as [$samples, $units]) {
            // The next key picture lies in this run of pictures of one length, or behind it.
            while ($key < $count && ($number = self::number($keys, 8 + 4 * $key) - 1) < $sample + $samples) {
                self::must($number >= $sample, 'the list of the key pictures');
                $now = $at + ($number - $sample) * $units;
                self::must($now > $last, 'the list of the key pictures');
                $longest = max($longest, $now - $last);
                $last = $now;
                $key++;
            }
            $sample += $samples;
            $at += $samples * $units;
        }
        self::must($key === $count, 'a key picture that is not there');

        return max($longest, $at - $last);
    }

    /** ISO 14496-1: the descriptors of `esds`, down to the first bytes of the decoder's own words. */
    private static function isAacLc(string $entry, int $from, int $to): bool
    {
        $parts = self::children($entry, 'mp4a', $from + 28, $to);
        $words = substr(self::body($entry, $parts['esds'][0]), 4);
        // ES descriptor 3 (id, flags), decoder 4 (0x40 = AAC, 13 bytes), its words 5: the first five bits are 2 = AAC-LC.
        $long = '(?:[\x80-\xFF]{0,3}[\x00-\x7F])';

        return preg_match("/^\\x03{$long}..\\x00\\x04{$long}\\x40.{12}\\x05{$long}[\\x10-\\x17]/s", $words) === 1;
    }

    /**
     * The boxes between two places, by name, counted against INSIDE.
     *
     * @return array<string, list<Box>>
     */
    private static function children(string $text, string $parent, int $from, int $to): array
    {
        $found = [];
        for ($at = $from, $number = 0; $at < $to; $number++) {
            self::must($number < self::MAX_BOXES, 'too many boxes');
            [$type, $body, $end] = self::head($text, $at, $at, $to);
            $often = self::INSIDE[$parent][$type] ?? null;
            self::must($often !== null && ($often === '*' || ! isset($found[$type])), "a box in {$parent}");
            $found[$type][] = ['type' => $type, 'from' => $body, 'to' => $end];
            $at = $end;
        }
        foreach (self::INSIDE[$parent] as $type => $often) {
            self::must($often !== '1' || isset($found[$type]), "a missing box in {$parent}");
        }

        return $found;
    }

    /**
     * @param  int  $offset  where the box begins in $text
     * @param  int  $at  where it begins in the file or in its parent
     * @return array{string, int, int} its name, the beginning of what it holds, its end
     */
    private static function head(string $text, int $offset, int $at, int $end): array
    {
        self::must($at + 8 <= $end, 'a box that is cut off');
        $size = self::number($text, $offset);
        $type = substr($text, $offset + 4, 4);
        $head = 8;
        if ($size === 1) {
            $size = self::number($text, $offset + 8, 8);
            $head = 16;
        }
        self::must($size >= $head && $size <= $end - $at, 'a box that is cut off');

        return [$type, $at + $head, $at + $size];
    }

    /** @param  Box  $box */
    private static function body(string $text, array $box): string
    {
        return substr($text, $box['from'], $box['to'] - $box['from']);
    }

    /**
     * `mvhd` or `mdhd`: units a second. The times of making stand in front of it and must be empty.
     *
     * @param  Box  $box
     */
    private static function scale(string $index, array $box): int
    {
        $body = self::body($index, $box);
        $wide = ord($body[0] ?? "\2");
        self::must($wide <= 1 && trim(substr($body, 4, 8 << $wide), "\0") === '', 'a time of making');
        $scale = self::number($body, 4 + (8 << $wide));
        self::must($scale > 0, 'a film without time');

        return $scale;
    }

    /**
     * The length it names, in milliseconds.
     *
     * @param  Box  $box
     */
    private static function length(string $index, array $box): int
    {
        // First, because it looks whether the box holds anything, and which way of writing it is.
        $scale = self::scale($index, $box);
        $body = self::body($index, $box);
        $wide = ord($body[0]);

        return intdiv(self::number($body, 8 + (8 << $wide), 4 << $wide) * 1000, $scale);
    }

    /**
     * `stts`: how many samples, and how long each of them.
     *
     * @return list<array{int, int}>
     */
    private static function pairs(string $body): array
    {
        $count = self::number($body, 4);
        self::must($count <= self::MAX_PACES && strlen($body) === 8 + 8 * $count, 'the list of the times');

        return array_map(fn (int $i): array => [self::number($body, 8 + 8 * $i), self::number($body, 12 + 8 * $i)], $count === 0 ? [] : range(0, $count - 1));
    }

    private static function number(string $text, int $at, int $bytes = 4): int
    {
        self::must($at >= 0 && $at + $bytes <= strlen($text), 'a box that is too short');
        $number = hexdec(bin2hex(substr($text, $at, $bytes)));
        // No number of a film we keep comes near this; larger ones would leave the whole numbers when they are multiplied.
        self::must($number < 2 ** 40, 'a number that is too large');

        return (int) $number;
    }

    /** @param  resource  $stream */
    private static function bytes($stream, int $at, int $count): string
    {
        $text = $count > 0 && fseek($stream, $at) === 0 ? stream_get_contents($stream, $count) : '';
        self::must(is_string($text) && strlen($text) === $count, 'a file that ends too early');

        return (string) $text;
    }

    /** @phpstan-assert true $isSo */
    private static function must(bool $isSo, string $rule): void
    {
        if (! $isSo) {
            throw new FilmRefused("Not one of our films: {$rule}.");
        }
    }
}
