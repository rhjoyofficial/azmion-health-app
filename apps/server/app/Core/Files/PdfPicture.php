<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The size a picture in a PDF says it has, and what is inside held against it, for PdfActiveContent. The viewer decodes a
 * picture before it looks at the size (Flate), or believes the size written inside the picture (JPEG, JPEG 2000): a file
 * of a few kilobytes could then ask for gigabytes in the browser of whoever opens it.
 *
 * What stands behind Flate, LZW or run lengths may be as long as the declared size needs: height times one row, rounded
 * up to whole bytes, one predictor byte a row and a small margin; the caller counts. A JPEG, JPEG 2000 or fax picture
 * may not be larger inside than declared. JBIG2 is decoded into the declared size, so that size alone counts. Nothing is
 * decoded here but the few bytes that hold a size, and a size that can not be found is a refusal.
 */
final class PdfPicture
{
    /** 40 million pixels of four parts, the most the viewer draws. A colour A4 page at 600 dpi is 104 million bytes. */
    public const int MAX_BYTES = 160_000_000;

    /** Filters whose result is a picture, whatever else the stream says it is: a soft mask need not call itself one. */
    public const array CODECS = ['DCTDecode', 'DCT', 'JPXDecode', 'JPX', 'CCITTFaxDecode', 'CCF', 'JBIG2Decode'];

    /** Keys of pictures inside page content. The viewer reads them here too, before the long ones; others do not. */
    private const array SHORT_KEYS = ['W', 'H', 'BPC', 'IM', 'CS'];

    /** Parts of a pixel where the colour space is written in full; an ICC profile or a reference says it elsewhere. */
    private const array PARTS = [
        'DeviceGray' => 1, 'CalGray' => 1, 'Indexed' => 1, 'Separation' => 1,
        'DeviceRGB' => 3, 'CalRGB' => 3, 'Lab' => 3, 'DeviceCMYK' => 4,
    ];

    /** The most parts a pixel can have in a PDF: taken where the file says it elsewhere. MAX_BYTES still holds. */
    private const int MOST_PARTS = 32;

    /** Encoders fill the last block: a picture may be this much wider and higher inside than declared. */
    private const int BLOCK = 16;

    /** Segments before the size of a JPEG: a photo has a handful, and up to some hundreds with a depth map in them. */
    private const int MAX_SEGMENTS = 10_000;

    /** Later heights (FF DC) in one JPEG: an honest one has at most one, and a reader takes only the first. */
    private const int MAX_LATER_HEIGHTS = 100;

    /** Places in one JPEG that look like a size where the viewer can not be followed: see everySize(). */
    private const int MAX_PLACES = 10_000;

    /** Boxes in front of the size of a JPEG 2000 picture: programs write about five, some with a few pieces of XML. */
    private const int MAX_BOXES = 1000;

    /** Bytes FF that may stand before the markers of a JPEG as filling, all together. */
    private const int MAX_FILLING = 65_536;

    /** The size of a JPEG 2000 picture stands near its start, behind its colour profile. */
    private const int MAX_JPX_HEAD = 1048576;

    /** Bytes the data may have once the filters before the picture's own are undone. */
    public readonly int $limit;

    private int $width;

    private int $height;

    private string $head = '';

    private int $segments = 0;

    private int $laterHeights = 0;

    private int $places = 0;

    /** Where the next box of a JPEG 2000 picture starts in $head, and how many were passed over. */
    private int $box = 0;

    private int $boxes = 0;

    private bool $started = false;

    /** Bytes of filling passed over so far. */
    private int $filling = 0;

    /** The segment of a program or a comment read last, or null when another one was. */
    private ?string $before = null;

    /** The end of the bytes everySize() has seen; null while the viewer can be followed. */
    private ?string $seen = null;

    /** A JPEG behind the segments that come before its data, and behind its first scan. */
    private bool $inData = false;

    private bool $ended = false;

    private bool $sized = false;

    /** Width and parts of a pixel as the JPEG itself has them, for a height that comes later. */
    private int $ownWidth = 0;

    private int $ownParts = 0;

    /**
     * @param  array<string, list<string>>  $entries  the dictionary of the stream
     * @param  string|null  $codec  its last filter, when that is one of CODECS
     * @param  bool  $packed  Flate, LZW or run lengths come before
     */
    public function __construct(array $entries, private readonly ?string $codec, bool $packed)
    {
        foreach (self::SHORT_KEYS as $key) {
            if (isset($entries[$key])) {
                throw self::refusal('a short key that readers understand in different ways');
            }
        }
        // Some programs write an empty picture of 0 x 0. Viewers leave it out, and it may hold no more than the margin.
        $empty = $codec === null && ($entries['Width'] ?? null) === ['0'] && ($entries['Height'] ?? null) === ['0'];
        $this->width = $empty ? 0 : self::side($entries['Width'] ?? null);
        $this->height = $empty ? 0 : self::side($entries['Height'] ?? null);
        if (! $empty && $this->width > intdiv(self::MAX_BYTES, $this->height)) {
            throw FileRefused::pdfPictureTooLarge();
        }
        $this->limit = match (true) {
            ! $packed => PHP_INT_MAX,
            // The data is still a JPEG, a fax or the like: small beside its pixels, but its profile may be larger.
            $codec !== null => PdfActiveContent::STREAM_CAP_BYTES,
            default => $this->bytes($entries),
        };
    }

    /**
     * A stream that has a width or a height and does not say it is a picture, or says it only by reference: named as a soft
     * mask it is drawn all the same, and the viewer makes room for the size it says. Where one side is missing it takes that
     * of the picture with the mask, which is not known here: refused. Other streams with a size (a halftone) have both and
     * a small one, so only the size is judged.
     *
     * @param  array<string, list<string>>  $entries
     */
    public static function assertSize(array $entries): void
    {
        if (array_intersect_key($entries, array_flip(['Width', 'Height', 'W', 'H'])) === []) {
            return;
        }
        if (isset($entries['W']) || isset($entries['H'])) {
            throw self::refusal('a short key that readers understand in different ways');
        }
        [$width, $height] = [$entries['Width'] ?? null, $entries['Height'] ?? null];
        if ($width === ['0'] && $height === ['0']) {
            return;
        }
        if (self::side($width) > intdiv(self::MAX_BYTES, self::side($height))) {
            throw FileRefused::pdfPictureTooLarge();
        }
    }

    /**
     * An object stream or an xref stream that says it is a picture as well. The viewer (pdf.js 6.5.438) goes by /Subtype,
     * or takes any stream named as a mask, and looks at no /Type. No program writes these keys there but /W, which every
     * xref stream has: a list, so no width to the viewer, which gives such a mask the width of its picture.
     *
     * @param  array<string, list<string>>  $entries
     */
    public static function assertNone(array $entries, bool $xref): void
    {
        $keys = ['Width', 'Height', ...($xref ? array_diff(self::SHORT_KEYS, ['W']) : self::SHORT_KEYS)];
        if (($entries['Subtype'] ?? null) === ['/Image'] || array_intersect_key($entries, array_flip($keys)) !== []) {
            throw FileRefused::pdfUnreadable('a stream that holds objects and is a picture too');
        }
    }

    /** Bytes of the picture itself, in pieces, once the filters before its own are undone. */
    public function read(string $bytes): void
    {
        match ($this->codec) {
            'DCTDecode', 'DCT' => $this->readJpeg($bytes),
            'JPXDecode', 'JPX' => $this->readJpx($bytes),
            default => null,
        };
    }

    /**
     * No more bytes come.
     *
     * @param  list<array<string, list<string>>>  $allParameters  those of all its filters
     */
    public function finish(array $allParameters): void
    {
        if (in_array($this->codec, ['CCITTFaxDecode', 'CCF'], true)) {
            foreach ($allParameters as $parameters) {
                $this->holds(
                    isset($parameters['Columns']) ? self::side($parameters['Columns']) : $this->width,
                    ($parameters['Rows'] ?? ['0']) === ['0'] ? $this->height : self::side($parameters['Rows']),
                    1,
                );
            }
        } elseif (! $this->sized && in_array($this->codec, ['DCTDecode', 'DCT', 'JPXDecode', 'JPX'], true)) {
            throw self::refusal('no size inside');
        } elseif ($this->endsInSize()) {
            throw self::refusal('data that ends inside its size');
        }
    }

    /** The bytes of a JPEG that still wait for more could give a size: a second frame header, or a later height. */
    private function endsInSize(): bool
    {
        // $seen may hold a line end in front of "endstream" as well, so what is whole only with two bytes more is cut too.
        return preg_match('/\A\xFF+[\xC0-\xC3\xC5-\xC7\xC9-\xCB\xCD-\xCF\xDC]/', $this->head) === 1
            || preg_match('/\xFF(?:\xDC.{0,5}|[\xC0-\xC2].{0,9})\z/s', $this->seen ?? '') === 1;
    }

    /**
     * What the declared size needs.
     *
     * @param  array<string, list<string>>  $entries
     */
    private function bytes(array $entries): int
    {
        $mask = ($entries['ImageMask'] ?? null) === ['true'];
        $bits = $entries['BitsPerComponent'] ?? ($mask ? ['1'] : null);
        if ($bits === null || ! in_array($bits, [['1'], ['2'], ['4'], ['8'], ['16']], true)) {
            throw self::refusal('no clear number of bits');
        }
        $parts = $mask ? 1 : self::parts($entries['ColorSpace'] ?? []);
        $rows = $this->height * (intdiv($this->width * $parts * (int) $bits[0] + 7, 8) + 1);

        return min(self::MAX_BYTES, $rows + intdiv($rows, 100) + 1024);
    }

    /** @param list<string> $space */
    private static function parts(array $space): int
    {
        $family = ltrim($space[0] ?? '', '/');
        if ($family === '[') {
            $family = ltrim($space[1] ?? '', '/');
            if ($family === 'DeviceN' && ($space[2] ?? null) === '[') {
                return max(1, (int) array_search(']', array_slice($space, 3), true));
            }
        }

        return self::PARTS[$family] ?? self::MOST_PARTS;
    }

    /** @param list<string>|null $value */
    private static function side(?array $value): int
    {
        $side = $value !== null && count($value) === 1 && ctype_digit($value[0]) && strlen($value[0]) <= 9 ? (int) $value[0] : 0;

        return $side > 0 ? $side : throw self::refusal('no clear size');
    }

    /** The size found inside must be the declared one, up to the blocks an encoder fills. */
    private function holds(int $width, int $height, int $parts): void
    {
        if ($width < 1 || $height < 1 || $parts < 1) {
            throw self::refusal('no clear size inside');
        }
        // Each factor is at most 2^32, so the products are compared as fractions, never past what an integer holds.
        if ($width / ($this->width + self::BLOCK) * $height > $this->height + self::BLOCK) {
            throw self::refusal('more inside than its size says');
        }
        if ($width / self::MAX_BYTES * $height * $parts > 1) {
            throw FileRefused::pdfPictureTooLarge();
        }
    }

    /** The segments up to the data give the size; then only a height that comes later is looked for. */
    private function readJpeg(string $bytes): void
    {
        if ($this->seen !== null) {
            $this->everySize($bytes);
        }
        if ($this->ended) {
            return;
        }
        $this->head .= $bytes;
        if (! $this->inData && ! $this->readSegments()) {
            return;
        }
        // "FF DC 00 04 height" in the first scan gives the height, and a reader takes it also when there was one already.
        // Any other marker but the restarts (D0 to D7) ends that scan; data never holds one by chance. Bytes below C0 are
        // no marker: the viewer (pdf.js) may look past them.
        $at = 0;
        while (preg_match('/\xFF[\xC0-\xCF\xD8-\xFE]/', $this->head, $found, PREG_OFFSET_CAPTURE, $at) === 1) {
            [[$marker, $at]] = $found;
            if ($marker !== "\xFF\xDC") {
                [$this->ended, $this->head] = [true, ''];

                return;
            }
            if (strlen($this->head) < $at + 8) {
                // Its end is still to come, and its own bytes can look like a marker: nothing behind it is read before.
                // Two bytes more, because the line end in front of "endstream" could stand in for its last ones.
                $this->head = substr($this->head, $at);

                return;
            }
            if (++$this->laterHeights > self::MAX_LATER_HEIGHTS) {
                throw self::refusal('a JPEG with more heights than any program writes');
            }
            if (substr($this->head, $at + 2, 2) !== "\0\4") {
                throw self::refusal('a JPEG whose later height is not as long as it says');
            }
            $this->holds($this->ownWidth, max(1, self::number($this->head, $at + 4, 2)), $this->ownParts);
            $at += 6;
        }
        $this->head = substr($this->head, max($at, strlen($this->head) - 1));
    }

    /**
     * From the first FF D8 to the data. Every segment must end where the next marker (or the filling before it) stands and
     * hold what its length says: otherwise readers go on at different places, and could find another size than this one.
     * True once the data starts.
     */
    private function readSegments(): bool
    {
        $at = 0;
        if (! $this->started) {
            $start = strpos($this->head, "\xFF\xD8");
            if ($start === false) {
                $this->head = substr($this->head, -1);

                return false;
            }
            [$this->started, $at] = [true, $start + 2];
        }
        while (strlen($this->head) >= $at + 4) {
            $filling = strspn($this->head, "\xFF", $at) - 1;
            if ($filling > 0) {
                $this->filled($at, $filling);
                $at += $filling;

                continue;
            }
            [$marker, $length] = [ord($this->head[$at + 1]), self::number($this->head, $at + 2, 2)];
            if ($this->head[$at] !== "\xFF" || $marker < 0xC0 || ($marker >= 0xD0 && $marker <= 0xD9)
                || $length < 2 || ++$this->segments > self::MAX_SEGMENTS) {
                throw self::refusal('a JPEG that can not be followed up to its data');
            }
            if (strlen($this->head) < $at + 2 + $length) {
                $this->segments--;
                break;
            }
            $body = substr($this->head, $at + 4, $length - 2);
            $this->segment($marker, $body);
            $this->before = ($marker >= 0xE0 && $marker <= 0xEF) || $marker === 0xFE ? $body : null;
            $at += 2 + $length;
            if ($marker === 0xDA) {
                $this->inData = true;
                break;
            }
        }
        $this->head = $at === 0 ? $this->head : substr($this->head, $at);

        return $this->inData;
    }

    /**
     * Bytes FF before a marker are filling and mean nothing. But behind the segment of a program or a comment the viewer
     * (pdf.js 6.5.438, readDataBlock) takes them for a wrong length and looks for a marker inside that segment. From there
     * on it can not be followed, so whatever it could take for a size must fit.
     */
    private function filled(int $at, int $filling): void
    {
        $this->filling += $filling;
        if ($this->filling > self::MAX_FILLING) {
            throw self::refusal('a JPEG with more filling than any program writes');
        }
        if ($this->before !== null && $this->seen === null) {
            $this->seen = '';
            $this->everySize($this->before.substr($this->head, $at));
        }
    }

    /** Checks each place that looks like a frame header (FF C0 to C2) or a later height (FF DC), wherever it stands. */
    private function everySize(string $bytes): void
    {
        $bytes = $this->seen.$bytes;
        // Counted before any is copied: four megabytes at once may come out of a few kilobytes of the file.
        $this->places += (int) preg_match_all('/\xFF[\xC0-\xC2\xDC]/', $bytes);
        if ($this->places > self::MAX_PLACES) {
            throw self::refusal('a JPEG with more places that look like a size than any program writes');
        }
        preg_match_all('/\xFF(?=[\xC0-\xC2].{3}(..)(..)(.))/s', $bytes, $headers, PREG_SET_ORDER);
        foreach ($headers as [, $height, $width, $parts]) {
            if ($width !== "\0\0" && $parts !== "\0") {
                $this->holds(self::number($width, 0, 2), max(1, self::number($height, 0, 2)), ord($parts));
            }
        }
        preg_match_all('/\xFF(?=\xDC..(..))/s', $bytes, $later);
        foreach ($later[1] as $height) {
            $this->holds($this->width, max(1, self::number($height, 0, 2)), 1);
        }
        $this->seen = substr($bytes, -11);
    }

    private function segment(int $marker, string $body): void
    {
        $size = strlen($body);
        $frame = $marker < 0xD0 && ! in_array($marker, [0xC4, 0xC8, 0xCC], true);
        $sound = match (true) {
            $frame => ! $this->sized && $size >= 6 && $size === 6 + 3 * ord($body[5]),
            $marker === 0xC4, $marker === 0xDB => self::tables($body, huffman: $marker === 0xC4) === $size,
            $marker === 0xDC, $marker === 0xDD => $size === 2,
            $marker === 0xDA => $this->sized && $size >= 1 && $size === 4 + 2 * ord($body[0]),
            default => true,
        };
        if (! $sound) {
            throw self::refusal('a JPEG whose parts are not as long as they say, or that has not one size');
        }
        if ($frame) {
            [$this->ownWidth, $this->ownParts] = [self::number($body, 3, 2), ord($body[5])];
            // A height of 0 comes later, see readJpeg().
            $this->holds($this->ownWidth, max(1, self::number($body, 1, 2)), $this->ownParts);
            $this->sized = true;
        }
    }

    /** Bytes the tables of a segment take when each is read to its end, as readers do. */
    private static function tables(string $body, bool $huffman): int
    {
        for ($at = 0; $at < strlen($body);) {
            $at += match (true) {
                $huffman => 17 + (int) array_sum(unpack('C*', substr($body, $at + 1, 16)) ?: []),
                ord($body[$at]) < 16 => 65,
                default => 129,
            };
        }

        return $at;
    }

    /** The first FF 51 is the size to the viewer, the one at the start of the code stream to the decoder: both must fit. */
    private function readJpx(string $bytes): void
    {
        if ($this->sized || $bytes === '') {
            return;
        }
        $this->head .= $bytes;
        $at = 0;
        if (str_starts_with($this->head, "\0\0\0\x0CjP  \r\n\x87\n")) {
            // The walk goes on where the piece before ended: from the start each time would cost the square of the size.
            $at = $this->box;
            while (strlen($this->head) >= $at + 8 && substr($this->head, $at + 4, 4) !== 'jp2c') {
                $length = self::number($this->head, $at, 4);
                $at += $length;
                if ($length < 8 || $at > self::MAX_JPX_HEAD || ++$this->boxes > self::MAX_BOXES) {
                    throw self::refusal('a JPEG 2000 file with no size near its start');
                }
            }
            $this->box = $at;
            if (strlen($this->head) < $at + 8) {
                return;
            }
            $at += self::number($this->head, $at, 4) === 1 ? 16 : 8;
        }
        // No box ends behind MAX_JPX_HEAD, so what is kept here never grows much past it.
        if (strlen($this->head) < $at + 42) {
            return;
        }
        if (substr($this->head, $at, 4) !== "\xFF\x4F\xFF\x51") {
            throw self::refusal('a JPEG 2000 picture with no size at its start');
        }
        // A palette in front ("pclr", entries, colours) makes that many parts out of one. Which box is the real one is not
        // asked: the most colours after any of these letters count.
        preg_match_all('/pclr(?=..(.))/s', substr($this->head, 0, $at), $palettes);
        $colours = max([0, ...array_map(ord(...), $palettes[1])]);
        foreach ([(int) strpos($this->head, "\xFF\x51"), $at + 2] as $size) {
            $this->holds(
                self::number($this->head, $size + 6, 4) - self::number($this->head, $size + 14, 4),
                self::number($this->head, $size + 10, 4) - self::number($this->head, $size + 18, 4),
                max($colours, self::number($this->head, $size + 38, 2)),
            );
        }
        [$this->sized, $this->head] = [true, ''];
    }

    /** The whole number that $length bytes at $at stand for. */
    private static function number(string $bytes, int $at, int $length): int
    {
        return (int) hexdec(bin2hex(substr($bytes, $at, $length)));
    }

    private static function refusal(string $why): FileRefused
    {
        return FileRefused::pdfUnreadable("a picture with {$why}");
    }
}
