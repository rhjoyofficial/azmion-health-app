<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Files\ContentType;

/**
 * How long is a recording (plan-WP-12 decision 24)? The file comes from a stranger's phone, so nothing in it is believed:
 *
 * - The length is counted from what a player would play: the samples of an MP4 with those of its pieces (`moof`), the packets of
 *   an OGG, the frames of plain AAC. The length in a header (`mvhd`, `mdhd`) is not even read: browsers write 0 or the first
 *   second there, and a hostile file what it likes.
 * - One sound and nothing else: AAC or Opus. A film, a second track, a second stream or another codec has no length here.
 * - Null = this cannot be read to the end, so it is refused. It never throws.
 * - Bounded: one walk through the file, a fixed depth (only the known path of boxes is opened), at most MAX_BOXES boxes, nothing
 *   copied but a few bytes at a time. Numbers that could overflow are floats and end at LONGEST.
 *
 * Boxes: ISO/IEC 14496-12. OGG: RFC 3533, Opus packets: RFC 6716 section 3, Opus in OGG: RFC 7845. AAC: ISO/IEC 13818-7 (ADTS).
 */
final class SoundLength
{
    /** Ten hours: "far too long" for every caller, and far from the end of an integer. */
    private const float LONGEST = 36_000.0;

    /** Two minutes in slices of a second need about 1,000. */
    private const int MAX_BOXES = 20_000;

    /** The shortest AAC frame lasts 10.7 ms, the packets of a browser 20 or 60. An average below this is a lie. */
    private const float SHORTEST_SAMPLE = 0.005;

    /** 640 kbit a second: more than AAC or Opus ever needs for one voice. A file with more bytes than this holds more sound. */
    private const int MOST_BYTES_A_SECOND = 80_000;

    private const array MP4_CODECS = ['mp4a', 'Opus'];

    /** The sampling rates of an ADTS header, by their index. */
    private const array AAC_RATES = [96000, 88200, 64000, 48000, 44100, 32000, 24000, 22050, 16000, 12000, 11025, 8000, 7350];

    private int $boxes = 0;

    private function __construct(private readonly string $bytes) {}

    public static function milliseconds(string $bytes): ?int
    {
        $file = new self($bytes);
        $seconds = match (ContentType::sniff(substr($bytes, 0, ContentType::HEAD_BYTES))) {
            'audio/mp4' => $file->mp4(),
            'audio/ogg' => $file->ogg(),
            'audio/aac' => $file->aac(),
            default => null,
        };

        return $seconds === null || $seconds <= 0.0 ? null : max(1, (int) round(min($seconds, self::LONGEST) * 1000));
    }

    // ------------------------------------------------------------ MP4

    private function mp4(): ?float
    {
        $top = $this->boxesIn(0, strlen($this->bytes), isFile: true);
        $moov = $this->only($top, 'moov');
        if ($moov === null) {
            return null;
        }
        $head = $this->head($moov);
        if ($head === null) {
            return null;
        }
        [$scale, $ticks, $samples, $default] = $head;

        $first = null;
        $end = 0.0;
        foreach ($top['moof'] ?? [] as $moof) {
            $pieces = $this->boxesIn(...$moof)['traf'] ?? null;
            if ($pieces === null) {
                return null;
            }
            foreach ($pieces as $traf) {
                $piece = $this->piece($traf, $default);
                if ($piece === null) {
                    return null;
                }
                [$start, $pieceTicks, $pieceSamples] = $piece;
                $ticks += $pieceTicks;
                $samples += $pieceSamples;
                if ($start !== null) {
                    $first = min($first ?? $start, $start);
                    $end = max($end, $start + $pieceTicks);
                }
            }
        }

        $sound = 0;
        foreach ($top['mdat'] ?? [] as [$from, $to]) {
            $sound += $to - $from;
        }
        $played = $ticks / $scale;
        if ($sound === 0 || $samples <= 0.0 || $played / $samples < self::SHORTEST_SAMPLE || $sound > self::MOST_BYTES_A_SECOND * max(1.0, $played)) {
            return null;
        }

        // A piece that begins later than the one before ended: the player waits, so the silence counts.
        return max($played, ($end - ($first ?? 0.0)) / $scale);
    }

    /**
     * The clock, the samples of a file without pieces, and the length a piece falls back on.
     *
     * @param  array{int, int}  $moov
     * @return array{int, float, float, int}|null [ticks a second, ticks, samples, default ticks of a sample]
     */
    private function head(array $moov): ?array
    {
        $in = $this->boxesIn(...$moov);
        $trak = $this->inside($this->only($in, 'trak'));
        $mdia = $this->inside($this->only($trak, 'mdia'));
        $stbl = $this->inside($this->only($this->inside($this->only($mdia, 'minf')), 'stbl'));
        $mdhd = $this->only($mdia, 'mdhd');
        $hdlr = $this->only($mdia, 'hdlr');
        $stsd = $this->only($stbl, 'stsd');
        $stts = $this->only($stbl, 'stts');
        if ($mdhd === null || $hdlr === null || $stsd === null || $stts === null || ! $this->playsOnce($trak)) {
            return null;
        }
        // Version 1 has two times of 64 bits before the clock, version 0 two of 32.
        $scale = $this->number($mdhd, $this->text($mdhd, 0, 1) === "\x01" ? 20 : 12);
        if (($scale ?? 0) === 0 || $this->text($hdlr, 8, 4) !== 'soun'
            || $this->number($stsd, 4) !== 1 || ! in_array($this->text($stsd, 12, 4), self::MP4_CODECS, true)) {
            return null;
        }

        $count = $this->number($stts, 4);
        if ($count === null || $count * 8 > $stts[1] - $stts[0] - 8) {
            return null;
        }
        $ticks = 0.0;
        $samples = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $many = (float) $this->number($stts, 8 + 8 * $i);
            $samples += $many;
            $ticks += $many * (float) $this->number($stts, 12 + 8 * $i);
        }

        $mvex = $this->only($in, 'mvex');
        $trex = $mvex === null ? null : $this->only($this->boxesIn(...$mvex), 'trex');

        return [(int) $scale, $ticks, $samples, $trex === null ? 0 : $this->number($trex, 12) ?? 0];
    }

    /**
     * An edit list can play one piece again and again. A phone writes one entry or none.
     *
     * @param  array<string, list<array{int, int}>>  $trak
     */
    private function playsOnce(array $trak): bool
    {
        if (! isset($trak['edts'])) {
            return true;
        }
        $elst = $this->only($this->inside($this->only($trak, 'edts')), 'elst');

        return $elst !== null && ($this->number($elst, 4) ?? 2) <= 1;
    }

    /**
     * One track of one piece.
     *
     * @param  array{int, int}  $traf
     * @return array{float|null, float, float}|null [where it begins, its ticks, its samples]
     */
    private function piece(array $traf, int $default): ?array
    {
        $in = $this->boxesIn(...$traf);
        $tfhd = $this->only($in, 'tfhd');
        $flags = $tfhd === null ? null : $this->number($tfhd, 0);
        if ($tfhd === null || $flags === null) {
            return null;
        }
        if (($flags & 0x8) !== 0) {
            // Behind the track's number stand an address (64 bits) and a description, each only when its flag is set.
            $default = $this->number($tfhd, 8 + (($flags & 0x1) !== 0 ? 8 : 0) + (($flags & 0x2) !== 0 ? 4 : 0));
            if ($default === null) {
                return null;
            }
        }

        $start = null;
        if (isset($in['tfdt'])) {
            $tfdt = $this->only($in, 'tfdt');
            $start = $tfdt === null ? null : $this->startOf($tfdt);
            if ($start === null) {
                return null;
            }
        }

        $ticks = 0.0;
        $samples = 0.0;
        foreach ($in['trun'] ?? [] as $trun) {
            $run = $this->run($trun, $default);
            if ($run === null) {
                return null;
            }
            $ticks += $run[0];
            $samples += $run[1];
        }

        return [$start, $ticks, $samples];
    }

    /** @param  array{int, int}  $tfdt */
    private function startOf(array $tfdt): ?float
    {
        $high = $this->number($tfdt, 4);
        if ($high === null || $this->text($tfdt, 0, 1) !== "\x01") {
            return $high === null ? null : (float) $high;
        }
        $low = $this->number($tfdt, 8);

        return $low === null ? null : $high * 4294967296.0 + $low;
    }

    /**
     * @param  array{int, int}  $trun
     * @return array{float, float}|null [ticks, samples]
     */
    private function run(array $trun, int $default): ?array
    {
        $flags = $this->number($trun, 0);
        $count = $this->number($trun, 4);
        if ($flags === null || $count === null) {
            return null;
        }
        $at = 8 + (($flags & 0x1) !== 0 ? 4 : 0) + (($flags & 0x4) !== 0 ? 4 : 0);
        $row = 0;
        foreach ([0x100, 0x200, 0x400, 0x800] as $field) {
            $row += ($flags & $field) !== 0 ? 4 : 0;
        }
        if ($count * $row > $trun[1] - $trun[0] - $at) {
            return null;
        }
        if (($flags & 0x100) === 0) {
            return [(float) $count * $default, (float) $count];
        }
        $ticks = 0.0;
        for ($i = 0; $i < $count; $i++) {
            // The length stands first in each row.
            $ticks += (float) $this->number($trun, $at + $row * $i);
        }

        return [$ticks, (float) $count];
    }

    /**
     * The boxes that stand side by side between two places, by their type. Empty when one of them cannot be right, so that nothing
     * is found in it. Only a last box of the file may say "to the end" (size 0).
     *
     * @return array<string, list<array{int, int}>> type => [where its content begins, where it ends]
     */
    private function boxesIn(int $from, int $to, bool $isFile = false): array
    {
        $found = [];
        while ($from < $to) {
            if (++$this->boxes > self::MAX_BOXES || $to - $from < 8) {
                return [];
            }
            $size = $this->number([$from, $to], 0) ?? 0;
            $type = substr($this->bytes, $from + 4, 4);
            $head = 8;
            if ($size === 1) {
                $high = $this->number([$from, $to], 8);
                $low = $this->number([$from, $to], 12);
                if ($high !== 0 || $low === null) {
                    return [];
                }
                $size = $low;
                $head = 16;
            } elseif ($size === 0 && $isFile) {
                $size = $to - $from;
            }
            if ($size < $head || $size > $to - $from) {
                return [];
            }
            $found[$type][] = [$from + $head, $from + $size];
            $from += $size;
        }

        return $found;
    }

    /**
     * The one box of this type; null when there is none or more than one: two readers would take two different ones.
     *
     * @param  array<string, list<array{int, int}>>  $boxes
     * @return array{int, int}|null
     */
    private function only(array $boxes, string $type): ?array
    {
        return count($boxes[$type] ?? []) === 1 ? $boxes[$type][0] : null;
    }

    /**
     * @param  array{int, int}|null  $box
     * @return array<string, list<array{int, int}>>
     */
    private function inside(?array $box): array
    {
        return $box === null ? [] : $this->boxesIn(...$box);
    }

    /**
     * A number of 32 bits inside a box; null when the box ends before it.
     *
     * @param  array{int, int}  $box
     */
    private function number(array $box, int $at): ?int
    {
        $from = $box[0] + $at;
        if ($from + 4 > $box[1]) {
            return null;
        }

        return (ord($this->bytes[$from]) << 24) | (ord($this->bytes[$from + 1]) << 16) | (ord($this->bytes[$from + 2]) << 8) | ord($this->bytes[$from + 3]);
    }

    /** @param  array{int, int}  $box */
    private function text(array $box, int $at, int $length): string
    {
        return $box[0] + $at + $length > $box[1] ? '' : substr($this->bytes, $box[0] + $at, $length);
    }

    // ------------------------------------------------------------ OGG

    /**
     * One stream of Opus. A packet can go on in the next page, so its first two bytes, which say how long it lasts, are gathered.
     * The time a page says counts too: a player goes there, whatever the packets hold.
     */
    private function ogg(): ?float
    {
        $size = strlen($this->bytes);
        $at = 0;
        $serial = null;
        $packets = 0;
        $begun = false;
        $start = '';
        $length = 0;
        $played = 0.0;
        $first = null;
        $last = 0;

        while ($at < $size) {
            if ($at + 27 > $size || substr_compare($this->bytes, "OggS\0", $at, 5) !== 0) {
                return null;
            }
            $isFirst = $at === 0;
            $flags = ord($this->bytes[$at + 5]);
            $granule = $this->granule($at + 6);
            $mine = substr($this->bytes, $at + 14, 4);
            $serial ??= $mine;
            $table = $at + 27;
            $segments = ord($this->bytes[$at + 26]);
            $body = $table + $segments;
            // The mark "beginning" (2) stands on the first page and on no other; "goes on" (1) agrees with the page before.
            if ($granule === null || $mine !== $serial || $body > $size || (($flags & 2) !== 0) !== $isFirst || (($flags & 1) !== 0) !== $begun) {
                return null;
            }

            $sounds = false;
            for ($i = 0; $i < $segments; $i++) {
                $part = ord($this->bytes[$table + $i]);
                if ($body + $part > $size) {
                    return null;
                }
                if (strlen($start) < 8 && $part > 0) {
                    $start .= substr($this->bytes, $body, min($part, 8 - strlen($start)));
                }
                $length += $part;
                $body += $part;
                $begun = $part === 255;
                if ($begun) {
                    continue;
                }
                if ($packets < 2) {
                    if ($start !== ['OpusHead', 'OpusTags'][$packets]) {
                        return null;
                    }
                } elseif ($length > 0) {
                    $lasts = self::opusSeconds($start);
                    if ($lasts === null) {
                        return null;
                    }
                    $played += $lasts;
                    $sounds = true;
                }
                $packets++;
                $start = '';
                $length = 0;
            }
            if ($granule >= 0 && $sounds) {
                $first ??= $granule;
                $last = max($last, $granule);
            }
            $at = $body;
        }

        // A time of an OGG with Opus always counts 48,000 a second.
        return $begun || $played <= 0.0 ? null : max($played, ($last - ($first ?? 0)) / 48000);
    }

    /** The time of a page; -1 when no packet ends on it, null for a time before the beginning. */
    private function granule(int $at): ?int
    {
        $value = unpack('P', $this->bytes, $at);
        $value = is_array($value) && is_int($value[1]) ? $value[1] : null;

        return $value === null || $value < -1 ? null : $value;
    }

    /** How long a packet lasts, from its first byte (and the second, when that holds the count of its frames). */
    private static function opusSeconds(string $start): ?float
    {
        $toc = ord($start[0]);
        $config = $toc >> 3;
        $frame = match (true) {
            $config < 12 => [10.0, 20.0, 40.0, 60.0][$config & 3],
            $config < 16 => [10.0, 20.0][$config & 1],
            default => [2.5, 5.0, 10.0, 20.0][$config & 3],
        };
        $frames = match ($toc & 3) {
            0 => 1,
            1, 2 => 2,
            default => isset($start[1]) ? ord($start[1]) & 63 : 0,
        };
        $lasts = $frame * $frames;

        return $lasts <= 0.0 || $lasts > 120.0 ? null : $lasts / 1000;
    }

    // ------------------------------------------------------------ AAC

    /** Every frame has a head of its own that says how long the frame is. They stand one behind the other to the end of the file. */
    private function aac(): ?float
    {
        $size = strlen($this->bytes);
        $played = 0.0;
        for ($at = 0; $at < $size;) {
            if ($at + 7 > $size || $this->bytes[$at] !== "\xFF" || (ord($this->bytes[$at + 1]) & 0xF6) !== 0xF0) {
                return null;
            }
            $rate = self::AAC_RATES[(ord($this->bytes[$at + 2]) >> 2) & 15] ?? null;
            $length = ((ord($this->bytes[$at + 3]) & 3) << 11) | (ord($this->bytes[$at + 4]) << 3) | (ord($this->bytes[$at + 5]) >> 5);
            if ($rate === null || $length < 7 || $at + $length > $size) {
                return null;
            }
            $played += 1024 * ((ord($this->bytes[$at + 6]) & 3) + 1) / $rate;
            $at += $length;
        }

        return $played;
    }
}
