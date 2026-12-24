<?php

declare(strict_types=1);

namespace App\Core\Files;

use InflateContext;

/**
 * Refuses PDFs that carry active content (spec/03 section 8.5 step 3; list in PdfTokens::ACTIVE_NAMES) and PDFs
 * it cannot check fully (reason pdf_unreadable: fail closed). One linear pass over the file:
 *  - the plain syntax is read by PdfTokens (strings and comments skipped as wholes, every name checked, work capped);
 *  - first, a quick pass over the plain syntax alone (streams skipped, nothing inflated) looks for /Encrypt: an
 *    encrypted PDF is refused as pdf_encrypted, since its strings and streams can not be read;
 *  - every stream's /Length must agree with where "endstream" is: a direct whole number, or a reference to an
 *    object that is one direct whole number, found by a verified xref entry. That object may be kept in an object
 *    stream (Ghostscript does it), but not when the stream is one itself: its length would need a stream to be read;
 *  - stream data starts on the line after the word "stream", as readers have it; anything but spaces before that line end is
 *    refused. An object number is at most PdfTokens::MAX_OBJECT_NUMBER, wherever a file names one;
 *  - an object stream (/Type /ObjStm, or any stream with /First: readers parse those as objects) is decoded and
 *    read the same way: that is where compressed dictionaries hide;
 *  - plain (unfiltered) page content is read the same way; compressed page content is decoded (a broken or
 *    oversized one is refused) but not read, and binary streams (images, fonts, colour profiles, metadata,
 *    functions) are never read as syntax: binary read as names would refuse honest files;
 *  - only object streams and xref streams are read behind a filter, so there any filter other than one FlateDecode is
 *    refused. The viewer decodes the other streams, so what they grow to is counted here first: Flate, also written as
 *    text (ReportLab does it), and run lengths. Two filters that make data grow, one behind the other, are refused on
 *    any stream, a picture too, and so is LZW outside pictures. Filter parameters by reference and data in an external
 *    file are refused, and on an xref stream parameters that do not stand as its filter does;
 *  - a picture (/Subtype /Image, or a filter that makes one) must say its size, and may not hold more: see PdfPicture;
 *    any other stream with a width and a height, as a soft mask may be written, may not say one too large to draw, and an
 *    object stream or xref stream may not have the kind or the size of a picture: readers draw one whatever its /Type;
 *  - xref tables and xref streams (PNG predictors; rows capped and counted against the token budget) are read,
 *    and at the end every in-use entry must land on an "N G obj" header this pass read; the object stream of every
 *    compressed entry, found as a reader finds it (newest section first, along /Prev), must be the very stream
 *    this pass decoded and read; and the last startxref, every /Prev and /XRefStm must land on an xref section it
 *    read. Every object reference in the trailers along that chain (/Root, required in the newest one, /Info and
 *    any other) must resolve the same way to an object this pass read; the newest /Root must be a catalog
 *    dictionary whose /Pages is a reference that resolves the same way. A file with no usable xref is refused;
 *  - reader repair is closed off: every byte this pass does not read as syntax (the raw data of every stream,
 *    compressed or not, and text strings and comments) is searched for object headers, "trailer" and "xref"
 *    (PdfHiddenStructure), and the last "startxref" in the raw bytes must be the one this pass read. So a reader
 *    that rebuilds the file, or follows a bad offset, finds no object this check did not read;
 *  - object syntax must be well formed: an unmatched "]", ">>", ">", "{", "}" or ")" is refused (PdfTokens);
 *  - bytes with no filter and no type that are no page content after all (Office writes a font's glyph list that way) are
 *    no refusal by themselves: from the broken token on they are searched for every active name (PdfTokens::searchBroken).
 * Decoding is capped per stream and per file and fed in small slices, so a zip bomb stops at the cap.
 * The time is bounded by the size of the file, never by its square: a text cut by the end of a read is searched on from
 * there, an object that many streams or trailers name is looked up once, xref rows are charged by their width.
 *
 * Offsets count from the "%PDF-" marker, as readers count them; a few bytes may stand before it (header()).
 *
 * pages() is the same pass, which also counts the pages (PdfPageCount) once everything above has passed.
 *
 * This is the second layer (plan-WP-11 R13): the first is that staff see a document only drawn inside our own page.
 *
 * Out of reach: what an image or font holds as content (a malformed JPEG aimed at a decoder, say) is not judged
 * here. The upload WP's antivirus scan and PDF rewrite (CDR) step covers that, and must run before a vault file is
 * marked available.
 */
final class PdfActiveContent
{
    public const int STREAM_CAP_BYTES = 32 * 1048576;

    public const int TOTAL_CAP_BYTES = 64 * 1048576;

    /** All pictures of a file behind Flate, LZW or run lengths together: five of the largest, thirty colour pages at 300 dpi. */
    public const int PICTURES_CAP_BYTES = 5 * PdfPicture::MAX_BYTES;

    public const int MAX_TOKENS = 2_000_000;

    private const array FLATE = ['FlateDecode', 'Fl'];

    private const array RUN_LENGTH = ['RunLengthDecode', 'RL'];

    private const array ASCII_HEX = ['ASCIIHexDecode', 'AHx'];

    /** Filters that only write bytes as text: ASCII85 five characters for four, hex two for one. */
    private const array TEXT = ['ASCII85Decode', 'A85', ...self::ASCII_HEX];

    private const array LZW = ['LZWDecode', 'LZW'];

    /** Filters that can turn a few bytes into many: 1,000 times for Flate, more for LZW. */
    private const array GROWING_FILTERS = [...self::FLATE, ...self::RUN_LENGTH, ...self::LZW];

    /** What five "!" add up to: "!" is the digit 0. */
    private const int ASCII_85_ZERO = 33 * (85 ** 4 + 85 ** 3 + 85 ** 2 + 85 + 1);

    /** Two bytes of run lengths are at most 128 bytes of data. */
    private const int RUN_LENGTH_GROWTH = 64;

    private const array BINARY_SUBTYPES = ['/Image', '/Type1C', '/CIDFontType0C', '/OpenType', '/XML'];

    private const int CHUNK = 65536;

    // At most this many compressed bytes go into zlib at once, so one call can not produce more than a few MB.
    private const int INFLATE_SLICE = 4096;

    // A single plain token (string, comment, word) longer than this is refused rather than buffered on.
    private const int MAX_TOKEN_BYTES = 8 * 1048576;

    private const int SKIP = 0;

    private const int INFLATE = 1;

    private const int INFLATE_AND_READ = 2;

    private const int READ_RAW = 3;

    private const int XREF = 4;

    /** A picture: what stands behind its filters is counted, never kept. */
    private const int PICTURE = 5;

    public const int MAX_XREF_ROWS = 1_000_000;

    /** Tokens in one array of filter parameters: one entry per filter, and no honest stream has more than a few. */
    public const int MAX_FILTER_PARAMETERS = 200;

    /** Readers look for "%PDF-" in the first 1,024 bytes. */
    private const int MAX_BEFORE_MARKER = 1000;

    /** Memory the check may take before it gives up on a file. A list that doubles goes past it once: 64 MB at most. */
    private const int MEMORY_BYTES = 40 * 1048576;

    /** Objects a page tree may name, before one is looked up. */
    private const int MAX_KIDS = 200_000;

    /** See places(): no entry kind has these low bits. */
    private const int TWO_PLACES = 3;

    private readonly PdfTokens $syntax;

    private readonly PdfHiddenStructure $hidden;

    /** Bytes read from the file so far, and the last 8 of them (a keyword may be split across reads). */
    private int $readBytes = 0;

    private string $readTail = '';

    /** Offset of the last "startxref" in the raw bytes, wherever it is: readers search for it backwards. */
    private ?int $lastStartxrefBytes = null;

    /**
     * Object stream header offset => object number => the /Pages value of the catalog it holds (see
     * PdfTokens::$catalogs).
     *
     * @var array<int, array<int, list<string>>>
     */
    private array $objectStreamCatalogs = [];

    private string $buffer = '';

    /** Offset of $buffer[0], from the "%PDF-" marker as every offset here. */
    private int $offset = 0;

    /** How many bytes stand before the "%PDF-" marker. */
    private int $marker = 0;

    /** The most memory_get_usage() may say during the pass. */
    private readonly int $memoryLimit;

    /** Objects in all object streams read so far. */
    private int $streamObjects = 0;

    private bool $eof = false;

    private int $decodedTotal = 0;

    private int $contentTokens = 0;

    private int $mode = self::SKIP;

    private ?InflateContext $inflate = null;

    /** The filter that wrote this stream's compressed data as text; null for none. */
    private ?string $textFilter = null;

    /** Text of $textFilter not decoded yet: less than one group, or everything from its end mark on. */
    private string $text = '';

    private bool $runLengths = false;

    private ?PdfPicture $picture = null;

    /** Counts what the LZW data or the run lengths of a picture stand for. */
    private PdfLzwLength|PdfRunLength|null $counter = null;

    private int $picturesTotal = 0;

    private int $streamDecoded = 0;

    private int $streamRaw = 0;

    private string $collected = '';

    /** @var array<string, list<string>> */
    private array $streamEntries = [];

    /** @var array{int, int, int}|null */
    private ?array $streamHeader = null;

    /**
     * Header offset of each object stream decoded and read => the objects its header lists (number => index).
     *
     * @var array<int, array<int, int>>
     */
    private array $objectStreams = [];

    private bool $isObjectStream = false;

    /** Size of the whole file when the stream can tell (0 when not): xref streams can list no more than it holds. */
    private int $fileBytes = 0;

    /** @var array<int, true> header offsets of xref streams read */
    private array $xrefStreams = [];

    /** Xref stream entries, packed like PdfTokens::$xrefLog. Kind 0 = free, 1 = in use, 2 = in an object stream. */
    private string $xrefLog = '';

    /** @var list<int> /Prev and /XRefStm offsets */
    private array $sectionPointers = [];

    /** @var array<int, array<string, int>> section offset => its /Prev and /XRefStm */
    private array $sectionLinks = [];

    /** @var array<int, array<string, list<string>>> section offset => its trailer or xref stream dictionary */
    private array $sectionDicts = [];

    /** @var array{int, int}|null the [number, generation] of the current stream's /Length object */
    private ?array $lengthObject = null;

    /**
     * Lengths to resolve at the end: number => generation => [fewest, most] raw data bytes of the streams that name it.
     *
     * @var array<int, array<int, array{int, int}>>
     */
    private array $pendingLengths = [];

    /** @var array<int, true> numbers that are the /Length of an object stream: they must stand in the plain file */
    private array $plainLengths = [];

    /** @var array<int, array<int, int>> object stream header offset => object number => value, for whole numbers */
    private array $objectStreamIntegers = [];

    /** @var array<int, string> object stream header offset => the indexes of what PdfTokens::opens() allows, packed (J), ascending */
    private array $objectStreamOpenings = [];

    /**
     * Counting pages: object stream header offset => object number => PdfPageCount::fact() of that object.
     *
     * @var array<int, array<int, int|array{bool, string|null, int|null}>>
     */
    private array $objectStreamFacts = [];

    /** Counting pages: the answer. */
    private int $pages = 0;

    /** @param resource $source */
    private function __construct(private $source, private readonly bool $countPages)
    {
        $this->syntax = new PdfTokens(recordStructure: true, pageFacts: $countPages);
        $this->hidden = new PdfHiddenStructure;
        $this->memoryLimit = $this->syntax->memoryLimit = memory_get_usage() + self::MEMORY_BYTES;
        $stat = fstat($source);
        $this->fileBytes = is_array($stat) ? (int) $stat['size'] : 0;
    }

    /**
     * @param  resource  $stream  read from its current position to the end; the caller rewinds
     * @return FileRefused|null the refusal to throw, or null when the PDF is clean
     */
    public static function check($stream): ?FileRefused
    {
        try {
            self::pass($stream, countPages: false);

            return null;
        } catch (FileRefused $refused) {
            return $refused;
        }
    }

    /**
     * The number of pages, for PdfPageCount::of(): every refusal of check() comes first.
     *
     * @param  resource  $stream  read from its current position to the end; the caller rewinds
     *
     * @throws FileRefused
     */
    public static function pages($stream): int
    {
        return self::pass($stream, countPages: true)->pages;
    }

    /**
     * @param  resource  $stream
     *
     * @throws FileRefused
     */
    private static function pass($stream, bool $countPages): self
    {
        $start = ftell($stream);
        $rewind = fn () => $start !== false && fseek($stream, $start) === 0
            ? null : throw FileRefused::pdfUnreadable('the file can not be read twice');
        // A quick byte search first, so most files are lexed once. An escaped "/Encr#79pt" (no honest writer
        // makes one) is still caught by the full pass, which refuses every /Encrypt name it reads.
        if (self::contains($stream, 'Encrypt')) {
            $rewind();
            $encrypted = self::encryption($stream);
            if ($encrypted !== null) {
                throw $encrypted;
            }
        }
        $rewind();

        $check = new self($stream, $countPages);
        $check->run();
        $check->checkXref();

        return $check;
    }

    /** @param resource $source */
    private static function contains($source, string $needle): bool
    {
        $tail = '';
        while (($read = fread($source, self::CHUNK)) !== false && $read !== '') {
            if (str_contains($tail.$read, $needle)) {
                return true;
            }
            $tail = substr($read, 1 - strlen($needle));
        }

        return false;
    }

    /**
     * The plain syntax alone, with stream data skipped and nothing inflated: is there an /Encrypt (trailer or xref
     * stream dictionary)? Anything else this pass trips on is left to the full pass, which refuses it properly.
     *
     * @param  resource  $source
     */
    private static function encryption($source): ?FileRefused
    {
        $tokens = new PdfTokens(encryptionOnly: true);
        $tokens->tokenLimit = self::MAX_TOKENS;
        [$buffer, $at, $eof, $inStream] = ['', 0, false, false];

        try {
            while (true) {
                if ($inStream) {
                    $end = strpos($buffer, 'endstream', $at);
                    if ($end !== false) {
                        [$at, $inStream] = [$end, false];

                        continue;
                    }
                    // Hold back the last bytes in case the keyword is split across reads.
                    $at = max($at, strlen($buffer) - 8);
                } else {
                    $at = $tokens->read($buffer, $at, $eof);
                    if ($tokens->streamDictionary !== null) {
                        [$tokens->streamDictionary, $inStream] = [null, true];

                        continue;
                    }
                    if (strlen($buffer) - $at > self::MAX_TOKEN_BYTES) {
                        return null;
                    }
                }
                if ($eof) {
                    return null;
                }
                $buffer = substr($buffer, $at);
                $at = 0;
                $read = fread($source, self::CHUNK);
                if ($read === false || $read === '') {
                    $eof = true;
                } else {
                    $buffer .= $read;
                }
            }
        } catch (FileRefused $refused) {
            return $refused->reason === 'pdf_encrypted' ? $refused : null;
        }
    }

    /**
     * Bytes before the marker (a scanner's or a mail program's) are dropped, unless they could be structure to a reader
     * that rebuilds the file.
     */
    private function header(): void
    {
        while (! $this->eof && strlen($this->buffer) < self::CHUNK) {
            $this->fill();
        }
        $at = strpos(substr($this->buffer, 0, self::CHUNK), '%PDF');
        if ($at === false || $at === 0) {
            return;
        }
        $before = substr($this->buffer, 0, $at);
        if ($at > self::MAX_BEFORE_MARKER || substr($this->buffer, $at, 5) !== '%PDF-' || str_contains($before, '<')) {
            throw FileRefused::pdfUnreadable('a file that does not start with %PDF-');
        }
        $this->hidden->stream($before);
        $this->hidden->endStream();
        $this->buffer = substr($this->buffer, $at);
        $this->marker = $at;
    }

    private function run(): void
    {
        $this->header();
        $at = 0;
        while (true) {
            $this->syntax->base = $this->offset;
            $this->syntax->tokenLimit = self::MAX_TOKENS - $this->contentTokens;
            $at = $this->syntax->read($this->buffer, $at, $this->eof);

            if ($this->syntax->streamDictionary !== null) {
                $dictionary = $this->syntax->streamDictionary;
                $this->syntax->streamDictionary = null;
                $this->advance($at);
                $at = 0;
                $this->readStream($dictionary);

                continue;
            }
            if ($this->eof) {
                $this->syntax->finish();

                return;
            }

            $this->advance($at);
            $at = 0;
            if (strlen($this->buffer) > self::MAX_TOKEN_BYTES) {
                throw FileRefused::pdfUnreadable('a single item is larger than 8 MB');
            }
            $this->fill();
        }
    }

    /** @param list<string> $dictionary */
    private function readStream(array $dictionary): void
    {
        $this->startStream(PdfTokens::entries($dictionary));

        // The data ends at the first "endstream"; the last bytes are held back in case the keyword is split.
        while (true) {
            $end = strpos($this->buffer, 'endstream');
            if ($end !== false) {
                $this->feed(substr($this->buffer, 0, $end));
                $this->advance($end);
                break;
            }
            if ($this->eof) {
                throw FileRefused::pdfUnreadable('a stream is never closed');
            }
            if (strlen($this->buffer) > 8) {
                $this->feed(substr($this->buffer, 0, -8));
                $this->advance(strlen($this->buffer) - 8);
            }
            $this->fill();
        }
        $this->hidden->endStream();

        // /Length must agree with where "endstream" is (up to its end of line): otherwise a reader that trusts
        // /Length would see other bytes as objects than this check did. An "endstream" inside the data fails here.
        // A /Length object is usually written after its stream: it is checked once the whole file is read.
        if ($this->lengthObject !== null) {
            [$number, $generation] = $this->lengthObject;
            if ($this->isObjectStream) {
                $this->plainLengths[$number] = true;
            }
            [$fewest, $most] = $this->pendingLengths[$number][$generation] ?? [$this->streamRaw, $this->streamRaw];
            $this->pendingLengths[$number][$generation] = [min($fewest, $this->streamRaw), max($most, $this->streamRaw)];
        } else {
            $length = (int) $this->streamEntries['Length'][0];
            self::lengthMatches($this->streamRaw, $length);
            if ($this->inflate === null) {
                // Unfiltered data is exactly /Length bytes; the end of line before "endstream" is not part of it.
                $this->collected = substr($this->collected, 0, $length);
            }
        }

        $this->finishStream();
    }

    /** @param array<string, list<string>> $entries */
    private function startStream(array $entries): void
    {
        $length = $entries['Length'] ?? [];
        $this->lengthObject = count($length) === 3 && $length[2] === 'R' ? [(int) $length[0], (int) $length[1]] : null;
        if ($this->lengthObject === null ? count($length) !== 1 || ! ctype_digit($length[0]) : ! PdfTokens::isObject($length[0], $length[1])) {
            throw FileRefused::pdfUnreadable('a stream length that is not a whole number or a reference to one');
        }
        if (isset($entries['F']) || isset($entries['FFilter']) || isset($entries['FDecodeParms'])) {
            throw FileRefused::pdfUnreadable('stream data in an external file');
        }
        foreach (['DecodeParms', 'DP'] as $key) {
            if (isset($entries[$key]) && ! self::plainParameters($entries[$key])) {
                throw FileRefused::pdfUnreadable('filter parameters by reference or in an unknown form');
            }
        }

        $type = $entries['Type'] ?? null;
        $subtype = $entries['Subtype'] ?? null;
        $objectStream = $type === ['/ObjStm'] || isset($entries['First']);
        $xref = $type === ['/XRef'];
        if ($objectStream && (int) ($entries['N'][0] ?? 0) > PdfTokens::MAX_STREAM_OBJECTS - $this->streamObjects) {
            throw FileRefused::pdfUnreadable('object streams with more than '.PdfTokens::MAX_STREAM_OBJECTS.' objects');
        }
        if ($xref && ($objectStream || isset($entries['N']))) {
            throw FileRefused::pdfUnreadable('a stream that is both an xref stream and an object stream');
        }
        if ($xref && $this->lengthObject !== null) {
            throw FileRefused::pdfUnreadable('an xref stream whose length is not direct');
        }
        $filters = self::filters($entries['Filter'] ?? null);
        $parameters = $entries['DecodeParms'] ?? $entries['DP'] ?? ['null'];
        if (isset($entries['DecodeParms'], $entries['DP'])) {
            throw FileRefused::pdfUnreadable('filter parameters given two times');
        }
        // Readers leave out a list beside one filter, one dictionary beside a list, and any without a filter: they would
        // then read other rows than this check, and so another file.
        if ($xref && $parameters !== ['null'] && ($filters === [] || ($entries['Filter'][0] === '[') !== ($parameters[0] === '['))) {
            throw FileRefused::pdfUnreadable('an xref stream whose filter parameters do not stand as its filter does');
        }
        $flate = count($filters) === 1 && in_array($filters[0], self::FLATE, true);
        // What is left of the filters of an ordinary stream once one that only writes bytes as text is taken off.
        $textFilter = in_array($filters[0] ?? '', self::TEXT, true) ? $filters[0] : null;
        $inner = $textFilter === null ? $filters : array_slice($filters, 1);
        $binary = ! $objectStream && (
            in_array($subtype[0] ?? '', self::BINARY_SUBTYPES, true)
            || $type === ['/Metadata']
            || isset($entries['Length1']) || isset($entries['Length2']) || isset($entries['Length3'])
            || isset($entries['N']) || isset($entries['FunctionType']) || isset($entries['BitsPerSample'])
            || (isset($entries['Width']) && isset($entries['Height'])));

        $this->streamEntries = $entries;
        $this->isObjectStream = $objectStream;
        $this->streamHeader = $this->syntax->lastHeader;
        $this->streamDecoded = 0;
        $this->streamRaw = 0;
        $this->collected = '';
        $this->inflate = null;
        $this->textFilter = null;
        $this->text = '';
        $this->runLengths = false;
        $this->counter = null;
        $this->picture = $objectStream || $xref ? null : self::picture($entries, $filters);

        // An object stream first: readers parse it as objects whatever else its dictionary says.
        $this->mode = match (true) {
            $objectStream && $filters === [] => self::READ_RAW,
            $objectStream && $flate => self::INFLATE_AND_READ,
            $xref && ($filters === [] || $flate) => self::XREF,
            $objectStream || $xref => throw FileRefused::pdfUnreadable(
                ($objectStream ? 'an object stream' : 'an xref stream').' uses a filter other than FlateDecode',
            ),
            count($filters) > 1 && count(array_intersect($filters, self::GROWING_FILTERS)) > 1 => throw FileRefused::pdfUnreadable(
                'a stream with two filters that both make it grow',
            ),
            $this->picture !== null => self::PICTURE,
            $filters === [] => $binary ? self::SKIP : self::READ_RAW,
            count($inner) === 1 && in_array($inner[0], self::FLATE, true) => self::INFLATE,
            $inner === [], count($inner) === 1 && in_array($inner[0], self::RUN_LENGTH, true) => self::SKIP,
            default => throw FileRefused::pdfUnreadable('a stream uses filters whose result can not be measured'),
        };

        if ($this->mode === self::INFLATE_AND_READ && self::number($entries, 'Predictor') > 1) {
            throw FileRefused::pdfUnreadable('an object stream uses a predictor');
        }
        $packed = $inner[0] ?? '';
        if ($this->mode === self::INFLATE || $this->mode === self::PICTURE) {
            $this->textFilter = $textFilter;
        }
        $this->runLengths = $this->mode === self::SKIP && in_array($packed, self::RUN_LENGTH, true);
        if ($this->mode === self::PICTURE) {
            $this->counter = match (true) {
                in_array($packed, self::LZW, true) => new PdfLzwLength(self::parameters($entries, $textFilter === null ? 0 : 1)),
                in_array($packed, self::RUN_LENGTH, true) => new PdfRunLength,
                default => null,
            };
        }
        $this->checkPredictor($entries);
        if ($this->mode !== self::SKIP && in_array($packed, self::FLATE, true)) {
            $context = inflate_init(ZLIB_ENCODING_DEFLATE);
            $this->inflate = $context !== false ? $context : throw FileRefused::pdfUnreadable('zlib is not available');
        }
    }

    private function feed(string $data): void
    {
        $this->streamRaw += strlen($data);
        // Raw bytes, whatever the stream: a repairing reader scans these, never the decoded data.
        $this->hidden->stream($data);

        if ($this->inflate === null) {
            if ($this->mode === self::READ_RAW || $this->mode === self::XREF) {
                $this->decoded($data);
            } elseif ($this->runLengths) {
                $this->grown(self::RUN_LENGTH_GROWTH * strlen($data));
            } elseif ($this->picture !== null) {
                $this->readPicture($this->textFilter === null ? $data : $this->fromText($data));
            }

            return;
        }
        $this->inflateBytes($this->textFilter === null ? $data : $this->fromText($data));
    }

    private function inflateBytes(string $data): void
    {
        foreach (str_split($data, self::INFLATE_SLICE) as $slice) {
            // Bytes after the end of the zlib data (the end of line before "endstream") are not content.
            if (inflate_get_status($this->inflate) === ZLIB_STREAM_END) {
                return;
            }
            $out = @inflate_add($this->inflate, $slice, ZLIB_SYNC_FLUSH);
            if ($out === false) {
                throw FileRefused::pdfUnreadable('broken compressed data');
            }
            $this->decoded($out);
        }
    }

    /**
     * The bytes that $data stands for: whole groups at once, the rest with the next piece or at the end. Readers differ on
     * anything but plain groups, an end mark and white space, and would then inflate other bytes than this check did: refused.
     */
    private function fromText(string $data, bool $last = false): string
    {
        $hex = in_array($this->textFilter, self::ASCII_HEX, true);
        // Form feed and NUL are white space by the PDF standard. Hex takes them; in ASCII85 the viewer (pdf.js 6.5.438,
        // Ascii85Stream) reads them as digits, so it would inflate other bytes than are counted here: refused below.
        $this->text .= str_replace([' ', "\t", "\r", "\n", ...($hex ? ["\f", "\0"] : [])], '', $data);
        preg_match($hex ? '/^(?:[0-9A-Fa-f]{2})*+/' : '/^(?:z|[!-u]{5})*+/', $this->text, $match);
        $whole = $match[0] ?? '';
        $this->text = substr($this->text, strlen($whole));
        $rest = $last ? (string) preg_replace($hex ? '/>\z/' : '/~>\z/', '', $this->text) : '';
        // Whole groups are gone: at most four digits and the end mark can be left.
        if (strlen($this->text) > 6 || ($last && preg_match($hex ? '/^[0-9A-Fa-f]?\z/' : '/^(?:[!-u]{2,4})?\z/', $rest) !== 1)) {
            throw FileRefused::pdfUnreadable('compressed data written as text that is not well formed');
        }
        if ($hex) {
            return (string) hex2bin($whole.($rest === '' ? '' : $rest.'0'));
        }

        $out = '';
        $digits = unpack('C*', str_replace('z', '!!!!!', $whole).($rest === '' ? '' : str_pad($rest, 5, 'u'))) ?: [];
        for ($i = 1, $end = count($digits); $i < $end; $i += 5) {
            $value = ((($digits[$i] * 85 + $digits[$i + 1]) * 85 + $digits[$i + 2]) * 85 + $digits[$i + 3]) * 85 + $digits[$i + 4] - self::ASCII_85_ZERO;
            if ($value > 0xFFFFFFFF) {
                throw FileRefused::pdfUnreadable('compressed data written as text that is not well formed');
            }
            $out .= pack('N', $value);
        }

        return $rest === '' ? $out : substr($out, 0, strlen($rest) - 5);
    }

    private function finishStream(): void
    {
        if ($this->textFilter !== null) {
            $rest = $this->fromText('', last: true);
            $this->inflate === null ? $this->readPicture($rest) : $this->inflateBytes($rest);
        }
        if ($this->inflate !== null && inflate_get_status($this->inflate) !== ZLIB_STREAM_END) {
            $out = @inflate_add($this->inflate, '', ZLIB_FINISH);
            if ($out === false || inflate_get_status($this->inflate) !== ZLIB_STREAM_END) {
                throw FileRefused::pdfUnreadable('compressed data is cut off');
            }
            $this->decoded($out);
        }

        if ($this->mode === self::INFLATE_AND_READ || $this->mode === self::READ_RAW) {
            $content = new PdfTokens(pageContent: ! $this->isObjectStream, pageFacts: $this->countPages && $this->isObjectStream);
            $content->tokenLimit = self::MAX_TOKENS - $this->contentTokens - $this->syntax->tokenCount;
            $content->objectLimit = PdfTokens::MAX_STREAM_OBJECTS - $this->streamObjects;
            $content->memoryLimit = $this->memoryLimit;
            try {
                $content->read($this->collected, 0, final: true);
                $content->finish();
            } catch (FileRefused $refused) {
                if ($this->isObjectStream || $content->brokenAt === null) {
                    throw $refused;
                }
                PdfTokens::searchBroken($this->collected, $content->brokenAt, $refused);
            }
            $this->contentTokens += $content->tokenCount;
            if ($content->streamDictionary !== null) {
                throw FileRefused::pdfUnreadable('a stream inside another stream');
            }
            $this->syntax->openActions += $content->openActions;
            if ($this->isObjectStream) {
                [$listed, $catalogs, $facts, $integers, $openings] = $this->objectStreamHeader($content->catalogs, $content->facts, $content->topLevel);
                $this->streamObjects += count($listed);
                if ($this->streamHeader !== null) {
                    $this->objectStreams[$this->streamHeader[2]] = $listed;
                    $this->objectStreamCatalogs[$this->streamHeader[2]] = $catalogs;
                    $this->objectStreamFacts[$this->streamHeader[2]] = $facts;
                    $this->objectStreamIntegers[$this->streamHeader[2]] = $integers;
                    $this->objectStreamOpenings[$this->streamHeader[2]] = $openings;
                }
            }
        }
        if ($this->mode === self::XREF) {
            $this->readXrefStream();
        }
        if ($this->isObjectStream || $this->mode === self::XREF) {
            // Only now: a script among its objects is the clearer reason.
            PdfPicture::assertNone($this->streamEntries, xref: ! $this->isObjectStream);
        }
        $this->picture?->finish(self::allParameters($this->streamEntries));

        $this->inflate = null;
        $this->collected = '';
    }

    /**
     * The header of the object stream just read: /N pairs "object number, offset" before /First. A reader takes
     * object k at /First plus its offset, skipping whitespace and comments; that must be where the token pass started
     * the k-th top-level value, one to one and in order, so no object starts inside a string, a comment or another
     * object. The header is exactly 2N whole numbers ending before /First; after it come exactly N values (a
     * reference "N G R" is one value). Anything else is refused.
     *
     * Returns number => index, number => /Pages value for the objects that are catalogs, number => page fact, number =>
     * value for the whole numbers, and the indexes of what an open action may name (see $objectStreamOpenings)
     * ($catalogs and $facts are keyed by where a dictionary starts).
     *
     * @param  array<int, list<string>>  $catalogs
     * @param  array<int, int|array{bool, string|null, int|null}>  $facts  PdfTokens::$facts of the content
     * @param  string  $topLevel  PdfTokens::$topLevel of the content
     * @return array{array<int, int>, array<int, list<string>>, array<int, int|array{bool, string|null, int|null}>, array<int, int>, string}
     */
    private function objectStreamHeader(array $catalogs, array $facts, string $topLevel): array
    {
        $count = $this->streamEntries['N'] ?? [];
        $first = $this->streamEntries['First'] ?? [];
        if (count($count) !== 1 || ! ctype_digit($count[0]) || count($first) !== 1 || ! ctype_digit($first[0])
            || (int) $first[0] > strlen($this->collected)) {
            throw FileRefused::pdfUnreadable('an object stream without a direct /N and /First');
        }
        [$objects, $first] = [(int) $count[0], (int) $first[0]];
        $token = function (int $i) use ($topLevel): array {
            $entry = 5 * $i + 5 <= strlen($topLevel) ? unpack('Nat/akind', $topLevel, 5 * $i) : false;

            return $entry === false ? [PHP_INT_MAX, ''] : [(int) $entry['at'], (string) $entry['kind']];
        };
        $tokens = intdiv(strlen($topLevel), 5);

        $header = [];
        for ($i = 0; $i < $tokens; $i++) {
            [$at, $kind] = $token($i);
            if ($at >= $first) {
                break;
            }
            $size = strspn($this->collected, '0123456789', $at);
            $value = (int) substr($this->collected, $at, min($size, 11));
            if ($kind !== 'd' || $at + $size > $first || $size > 10 || count($header) === 2 * $objects
                || (count($header) % 2 === 0 && $value > PdfTokens::MAX_OBJECT_NUMBER)) {
                throw FileRefused::pdfUnreadable('an object stream whose header does not list its objects');
            }
            $header[] = $value;
            $this->withinMemory();
        }
        if (count($header) !== 2 * $objects) {
            throw FileRefused::pdfUnreadable('an object stream whose header does not list its objects');
        }

        [$values, $kinds] = [[], ''];
        while ($i < $tokens) {
            if (count($values) === $objects) {
                throw FileRefused::pdfUnreadable('an object stream holding more objects than its header lists');
            }
            $values[] = $token($i)[0];
            $reference = $token($i)[1] === 'd' && $token($i + 1)[1] === 'd' && $token($i + 2)[1] === 'R';
            $kinds .= $reference ? 'r' : $token($i)[1];
            $i += $reference ? 3 : 1;
            $this->withinMemory();
        }
        if (count($values) !== $objects) {
            throw FileRefused::pdfUnreadable('an object stream holding fewer objects than its header lists');
        }

        [$listed, $found, $foundFacts, $integers, $openings] = [[], [], [], [], ''];
        for ($k = 0; $k < $objects; $k++) {
            [$number, $offset] = [$header[2 * $k], $header[2 * $k + 1]];
            if (isset($listed[$number])) {
                throw FileRefused::pdfUnreadable('an object stream whose header does not list its objects');
            }
            if (self::skipSpace($this->collected, $first + $offset) !== $values[$k]) {
                throw FileRefused::pdfUnreadable("object {$number} does not start where its object stream header says");
            }
            $this->withinMemory();
            $listed[$number] = $k;
            if (isset($catalogs[$values[$k]])) {
                $found[$number] = $catalogs[$values[$k]];
            }
            if (isset($facts[$values[$k]])) {
                $foundFacts[$number] = $facts[$values[$k]];
            }
            $digits = $kinds[$k] === 'd' ? strspn($this->collected, '0123456789', $values[$k]) : 0;
            if ($digits > 0 && $digits <= 10) {
                $integers[$number] = (int) substr($this->collected, $values[$k], $digits);
            } elseif ($kinds[$k] === 'D') {
                $openings .= pack('J', $k);
            }
        }

        return [$listed, $found, $foundFacts, $integers, $openings];
    }

    /** Where a reader starting at $at finds the next token: whitespace and comments skipped. */
    private static function skipSpace(string $bytes, int $at): int
    {
        while ($at < strlen($bytes)) {
            $at += strspn($bytes, "\0\t\n\f\r ", $at);
            if (($bytes[$at] ?? '') !== '%') {
                break;
            }
            $at += strcspn($bytes, "\r\n", $at);
        }

        return $at;
    }

    /**
     * The picture this stream is, or null. Its filters are at most one that writes bytes as text, one that packs them and
     * one that makes a picture, in this order: anything else can not be measured.
     *
     * @param  array<string, list<string>>  $entries
     * @param  list<string>  $filters
     */
    private static function picture(array $entries, array $filters): ?PdfPicture
    {
        $last = $filters === [] ? '' : $filters[count($filters) - 1];
        $codec = in_array($last, PdfPicture::CODECS, true) ? $last : null;
        if ($codec === null && ($entries['Subtype'] ?? null) !== ['/Image']) {
            PdfPicture::assertSize($entries);

            return null;
        }
        $before = $codec === null ? $filters : array_slice($filters, 0, -1);
        if (in_array($before[0] ?? '', self::TEXT, true)) {
            array_shift($before);
        }
        $packed = array_shift($before);
        // Behind LZW and run lengths only a length is known, so the size inside a JPEG could not be read there.
        if ($before !== [] || ($packed !== null && ! in_array($packed, $codec === null ? self::GROWING_FILTERS : self::FLATE, true))) {
            throw FileRefused::pdfUnreadable('a picture with filters whose result can not be measured');
        }

        return new PdfPicture($entries, $codec, $packed !== null);
    }

    /** Bytes of a picture behind the filter that writes them as text, if any; Flate comes by inflateBytes(). */
    private function readPicture(string $bytes): void
    {
        if ($this->counter !== null) {
            $this->pictureGrown($this->counter->add($bytes));
        } else {
            $this->picture?->read($bytes);
        }
    }

    private function pictureGrown(int $bytes): void
    {
        $this->streamDecoded += $bytes;
        $this->picturesTotal += $bytes;
        $limit = $this->picture->limit ?? 0;
        if ($this->streamDecoded > $limit) {
            throw $limit === PdfPicture::MAX_BYTES
                ? FileRefused::pdfPictureTooLarge() : FileRefused::pdfUnreadable('a picture that holds more than its size needs');
        }
        if ($this->picturesTotal > self::PICTURES_CAP_BYTES) {
            throw FileRefused::pdfPictureTooLarge();
        }
    }

    /**
     * A reader that undoes a predictor always writes a whole row, however few bytes are left: /Columns alone could ask for
     * gigabytes. So that row is counted like bytes the stream holds; on a picture it must fit under the picture's limit.
     *
     * @param  array<string, list<string>>  $entries
     */
    private function checkPredictor(array $entries): void
    {
        if ($this->mode === self::XREF || $this->mode === self::READ_RAW || (! isset($entries['DecodeParms']) && ! isset($entries['DP']))) {
            return;
        }
        foreach (self::allParameters($entries) as $parameters) {
            if (! isset($parameters['Predictor'])) {
                continue;
            }
            $row = 1 / 8;
            foreach (['Columns' => 1, 'Colors' => 1, 'BitsPerComponent' => 8] as $key => $default) {
                $value = $parameters[$key] ?? [(string) $default];
                if (count($value) !== 1 || ! ctype_digit($value[0])) {
                    throw FileRefused::pdfUnreadable("a predictor whose /{$key} is not a whole number");
                }
                $row *= (float) $value[0];
            }
            if ($row > ($this->picture !== null ? min($this->picture->limit, PdfPicture::MAX_BYTES) : self::STREAM_CAP_BYTES) || isset($parameters['BPC'])) {
                throw FileRefused::pdfUnreadable('a predictor with a row larger than its stream may be');
            }
            $this->picture === null ? $this->grown((int) ceil($row)) : $this->picturesTotal += (int) ceil($row);
        }
    }

    private function grown(int $bytes): void
    {
        $this->streamDecoded += $bytes;
        $this->decodedTotal += $bytes;
        if ($this->streamDecoded > self::STREAM_CAP_BYTES || $this->decodedTotal > self::TOTAL_CAP_BYTES) {
            throw FileRefused::pdfUnreadable('a stream grows past the safe size limit');
        }
    }

    private function decoded(string $bytes): void
    {
        if ($this->picture !== null) {
            $this->pictureGrown(strlen($bytes));
            $this->picture->read($bytes);

            return;
        }
        $this->grown(strlen($bytes));
        if ($this->mode !== self::INFLATE) {
            $this->collected .= $bytes;
            $this->withinMemory();
        }
    }

    /** One plain rule for whatever a hostile file piles up: over the limit, the file is refused. */
    private function withinMemory(): void
    {
        if (memory_get_usage() > $this->memoryLimit) {
            throw FileRefused::pdfUnreadable('it takes too much memory to check');
        }
    }

    /**
     * Xref stream (PDF 1.5): rows of /W field widths, optionally PNG-predicted, for the objects in /Index. The row
     * count is capped and spent from the token budget before any row is decoded.
     */
    private function readXrefStream(): void
    {
        $entries = $this->streamEntries;
        if (isset($entries['XRefStm'])) {
            // Only a table's trailer may name one; some readers follow it here too, others do not.
            throw FileRefused::pdfUnreadable('an xref stream that names a second one');
        }
        $widths = self::integers($entries['W'] ?? [], bracketed: true);
        if (count($widths) !== 3 || max($widths) > 8) {
            throw FileRefused::pdfUnreadable('an xref stream with field widths it can not read');
        }
        $rowSize = array_sum($widths);
        if ($rowSize < 2) {
            throw FileRefused::pdfUnreadable('an xref stream with rows narrower than 2 bytes');
        }
        $size = self::number($entries, 'Size', inParameters: false);
        $index = isset($entries['Index']) ? self::integers($entries['Index'], bracketed: true) : [0, $size];
        if ($size < 0 || $index === [] || count($index) % 2 !== 0) {
            throw FileRefused::pdfUnreadable('an xref stream without a readable /Size or /Index');
        }
        $rows = 0;
        for ($i = 1; $i < count($index); $i += 2) {
            $rows += $index[$i];
        }

        // Every object takes some bytes of the file: a long list in a small file is a decompression trick.
        $fileBytes = max($this->fileBytes, $this->offset + strlen($this->buffer));
        if (max($size, $rows) > self::MAX_XREF_ROWS - intdiv(strlen($this->xrefLog), PdfTokens::ENTRY_BYTES)) {
            throw FileRefused::pdfUnreadable('xref streams with more than '.self::MAX_XREF_ROWS.' entries');
        }
        if (max($size, $rows) > intdiv($fileBytes, 2)) {
            throw FileRefused::pdfUnreadable('an xref stream that lists more objects than the file can hold');
        }
        // By their width: a predicted row is decoded byte by byte.
        $this->contentTokens += max($rows, intdiv($rows * $rowSize, 4));
        if ($this->contentTokens + $this->syntax->tokenCount > self::MAX_TOKENS) {
            throw FileRefused::pdfUnreadable('too many tokens');
        }

        $predictor = self::number($entries, 'Predictor');
        $png = $predictor >= 10 && $predictor <= 15;
        if ($png && (self::number($entries, 'Colors') > 1 || ! in_array(self::number($entries, 'BitsPerComponent'), [-1, 8], true)
            || self::number($entries, 'Columns') !== $rowSize)) {
            throw FileRefused::pdfUnreadable('an xref stream predictor with parameters it does not decode');
        }
        if (! $png && $predictor > 1) {
            throw FileRefused::pdfUnreadable('an xref stream predictor it does not decode');
        }
        if (strlen($this->collected) !== $rows * ($rowSize + ($png ? 1 : 0))) {
            throw FileRefused::pdfUnreadable('an xref stream whose rows do not match its /Index');
        }
        $data = $png ? self::unpredictPng($this->collected, $rowSize) : $this->collected;
        $this->collected = '';

        $section = $this->streamHeader[2] ?? PdfTokens::NO_SECTION;
        $at = 0;
        for ($pair = 0; $pair < count($index); $pair += 2) {
            for ($k = 0; $k < $index[$pair + 1]; $k++) {
                $this->withinMemory();
                $fields = [];
                foreach ($widths as $width) {
                    $fields[] = $width === 0 ? null : self::field(substr($data, $at, $width));
                    $at += $width;
                }
                $kind = $fields[0] ?? 1;
                $this->xrefLog .= match ($kind) {
                    0 => PdfTokens::xrefEntry(0, $index[$pair] + $k, 0, 0, $section),
                    1 => PdfTokens::xrefEntry(1, $index[$pair] + $k, $fields[1] ?? 0, $fields[2] ?? 0, $section),
                    2 => PdfTokens::xrefEntry(2, $index[$pair] + $k, $fields[1] ?? 0, $fields[2] ?? 0, $section),
                    default => throw FileRefused::pdfUnreadable('an xref stream entry of an unknown type'),
                };
            }
        }

        if ($this->streamHeader !== null) {
            $this->xrefStreams[$this->streamHeader[2]] = true;
            $this->sectionDicts[$this->streamHeader[2]] = $entries;
        }
        $this->pointers($entries, $this->streamHeader[2] ?? null);
    }

    /** A big-endian xref field of up to 8 bytes; values past 32 bits are no real offset or object number. */
    private static function field(string $bytes): int
    {
        if (strlen($bytes) > 4 && trim(substr($bytes, 0, -4), "\0") !== '') {
            throw FileRefused::pdfUnreadable('an xref entry with values out of range');
        }

        return (int) hexdec(bin2hex(substr($bytes, -4)));
    }

    private function checkXref(): void
    {
        if ($this->syntax->startxrefs === []) {
            throw FileRefused::pdfUnreadable('no xref: the file has no startxref');
        }
        // Readers take the last "startxref" in the raw bytes: it must be the one read here, not one in a comment,
        // a string or stream data.
        if ($this->lastStartxrefBytes - $this->marker !== $this->syntax->startxrefAt[count($this->syntax->startxrefAt) - 1]) {
            throw FileRefused::pdfUnreadable('the last startxref of the file is not in its structure');
        }
        foreach ($this->syntax->trailers as [$section, $trailer]) {
            $entries = PdfTokens::entries($trailer);
            $this->pointers($entries, $section);
            if ($section !== null) {
                $this->sectionDicts[$section] = $entries;
            }
            $this->withinMemory();
        }

        // A reader starts at the last startxref and follows /Prev and /XRefStm. An earlier startxref is read by no
        // one; a linearized file's first-page section writes 0 there. Any other value must still be a section.
        $sections = $this->syntax->xrefTables + $this->xrefStreams;
        $earlier = array_slice($this->syntax->startxrefs, 0, -1);
        $pointers = [...array_slice($this->syntax->startxrefs, -1), ...$this->sectionPointers,
            ...array_filter($earlier, fn (int $pointer): bool => $pointer !== 0)];
        foreach ($pointers as $pointer) {
            if (! isset($sections[$pointer])) {
                throw FileRefused::pdfUnreadable("an xref pointer ({$pointer}) that lands on no xref section");
            }
        }
        // A reader that counts from the first byte must not find a section too: it would read another file.
        $newestAt = $pointers[0];
        foreach ($this->marker > 0 ? array_keys($sections) : [] as $section) {
            if ($section < $newestAt && $section >= $newestAt - $this->marker) {
                throw FileRefused::pdfUnreadable('offsets that lead somewhere from the first byte as well as from %PDF-');
            }
        }
        $order = $this->sectionOrder();
        if ($this->syntax->linearized && array_diff_key($sections, $order) !== []) {
            // A reader that loads a linearized file in parts starts at its first section: it must be on the same chain.
            throw FileRefused::pdfUnreadable('a linearized file with an xref section the last startxref does not lead to');
        }

        // Every in-use entry lands on a header with its number and generation; note the object streams named.
        $headers = array_keys($this->syntax->objectHeaders);
        sort($headers);
        $objectStreams = [];
        foreach ($this->xrefEntries() as [$kind, $number, $field, $generation]) {
            if ($kind === 1) {
                $header = self::firstAtOrAfter($headers, $field);
                $landed = $header !== null && $this->syntax->headerLeadIn[$header] <= $field;
                if (! $landed || $this->syntax->objectHeaders[$header] !== PdfTokens::objectKey($number, $generation)) {
                    throw FileRefused::pdfUnreadable("xref entry for object {$number} lands on no matching object header");
                }
            } elseif ($kind === 2) {
                $objectStreams[$field] = true;
                if (count($objectStreams) > count($this->objectStreams)) {
                    throw FileRefused::pdfUnreadable('objects are listed in more object streams than the file has');
                }
            }
        }

        // Every entry for those object streams, the trailer references and /Length objects; where streams are defined.
        $references = $this->trailerReferences($order);
        $wanted = $objectStreams;
        foreach ($references as [$number]) {
            $wanted[$number] = true;
        }
        $wanted += array_fill_keys(array_keys($this->pendingLengths), true);
        $wanted += array_fill_keys(array_column($this->syntax->openActions, 0), true);
        foreach ([$this->syntax->catalogs, ...$this->objectStreamCatalogs] as $catalogs) {
            foreach ($catalogs as $pages) {
                if (count($pages) === 3 && ctype_digit($pages[0]) && PdfTokens::isObject($pages[0])) {
                    $wanted[(int) $pages[0]] = true;
                }
            }
        }
        $listed = [];
        foreach ($this->xrefEntries() as $entry) {
            if (isset($wanted[$entry[1]])) {
                $listed[$entry[1]][] = $entry;
            }
        }
        $defined = [];
        foreach ($this->syntax->objectHeaders as $offset => $key) {
            $number = PdfTokens::keyNumber($key);
            if (isset($objectStreams[$number])) {
                $defined[$number][] = $offset;
            }
        }

        $streamAt = [];
        foreach (array_keys($objectStreams) as $number) {
            if (count($defined[$number] ?? []) > 1) {
                throw FileRefused::pdfUnreadable("object {$number}, used as an object stream, is defined twice");
            }
            $at = $this->objectStreamAt($number, $listed[$number] ?? [], $order, $headers);
            if (! isset($this->objectStreams[$at])) {
                throw FileRefused::pdfUnreadable("objects are listed in object {$number}, which is no object stream read");
            }
            $streamAt[$number] = $at;
        }

        // A reader opens the object stream and takes the object at the entry's index: that slot of the stream's
        // header must hold this very object number.
        foreach ($this->xrefEntries() as [$kind, $number, $stream, $index]) {
            if ($kind === 2 && ($this->objectStreams[$streamAt[$stream] ?? -1][$number] ?? null) !== $index) {
                throw FileRefused::pdfUnreadable("object {$number} is not at index {$index} of object stream {$stream}");
            }
        }

        // Each reference resolves, newest section first, to an in-use entry: on a header this pass read (checked
        // above), or in an object stream this pass read (checked just before).
        $newest = [];
        foreach ($references as [$number, $generation, $key]) {
            if (! array_key_exists($number, $newest)) {
                $newest[$number] = self::newestEntry($listed[$number] ?? [], $order);
            }
            $entry = $newest[$number];
            $resolves = match ($entry[0] ?? 0) {
                1 => $entry[3] === $generation,
                2 => $generation === 0,
                default => false,
            };
            if (! $resolves) {
                throw FileRefused::pdfUnreadable("the trailer's /{$key} ({$number} {$generation} R) is no object this check read");
            }
        }

        $treeRoot = $this->checkCatalog($order, $listed, $headers, $streamAt);
        $this->checkOpenActions($order, $listed, $headers, $streamAt);

        // Many streams may name one number, under many generations, and the xref may list it as often: one look each.
        foreach ($this->pendingLengths as $number => $generations) {
            $values = $this->lengthValues($number, $listed[$number] ?? [], $headers, $streamAt);
            foreach ($generations as $generation => [$fewest, $most]) {
                [$least, $largest] = $values[$generation] ?? throw FileRefused::pdfUnreadable("stream length object {$number} is missing");
                self::lengthMatches($fewest, $largest);
                self::lengthMatches($most, $least);
            }
        }

        // Last of all: a file refused for anything above is never counted.
        if ($this->countPages) {
            $this->pages = $this->pageCount($treeRoot, $order, $headers, $streamAt);
        }
    }

    /**
     * The page count from what the pass noted, each object found where a reader finds it, and where a reader that
     * rebuilds the file finds it.
     *
     * @param  int  $treeRoot  object key of the page tree's root
     * @param  array<int, array{int, int}>  $order
     * @param  list<int>  $headers
     * @param  array<int, int>  $streamAt
     */
    private function pageCount(int $treeRoot, array $order, array $headers, array $streamAt): int
    {
        $catalog = (int) ($this->sectionDicts[(int) array_key_first($order)]['Root'][0] ?? -1);
        $pageNumbers = [];
        $wanted = [$catalog => true, PdfTokens::keyNumber($treeRoot) => true];
        foreach ([$this->syntax->facts, ...$this->objectStreamFacts] as $source => $facts) {
            foreach ($facts as $at => $fact) {
                if (PdfPageCount::isPage($fact)) {
                    // By number: a page written anew by a later save is still one page.
                    $pageNumbers[$source === 0 ? PdfTokens::keyNumber($this->syntax->objectHeaders[$at]) : $at] = true;
                }
                foreach (PdfPageCount::kidsOf($fact) as $key) {
                    $wanted[PdfTokens::keyNumber($key)] = true;
                }
                if (count($wanted) > self::MAX_KIDS) {
                    throw FileRefused::pdfUnreadable('a page tree that names more than '.self::MAX_KIDS.' objects');
                }
            }
            $this->withinMemory();
        }

        if (count($this->syntax->roots) > 1) {
            // Readers that rebuild the file differ on which trailer they take.
            throw FileRefused::pdfUnreadable('a file whose trailers name different catalogs');
        }

        $pageObjects = count($pageNumbers);
        $places = $this->places($wanted, $order);
        unset($pageNumbers, $wanted);
        [$facts, $stands] = [[], []];
        foreach ($places as $number => $place) {
            if ($place === self::TWO_PLACES && $number === $catalog) {
                throw FileRefused::pdfUnreadable('the catalog is listed in two places at once');
            }
            [$kind, $field] = [$place & 3, $place >> 2];
            $header = $kind === 1 ? (int) self::firstAtOrAfter($headers, $field) : -1;
            [$key, $fact] = match ($kind) {
                1 => [$this->syntax->objectHeaders[$header], $this->syntax->facts[$header] ?? null],
                2 => [PdfTokens::objectKey($number, 0), $this->objectStreamFacts[$streamAt[$field] ?? -1][$number] ?? null],
                default => [0, null],
            };
            if ($kind === 1 || $kind === 2) {
                $stands[$number] = (($kind === 1 ? $header : $streamAt[$field]) << 16) | PdfTokens::keyGeneration($key);
            }
            if ($fact !== null) {
                $facts[$key] = $fact;
            }
            $this->withinMemory();
        }
        $this->sameWhenRebuilt($stands);

        return PdfPageCount::total($treeRoot, $facts, $pageObjects);
    }

    /**
     * A reader that does not trust the xref rebuilds the file from its objects, and then the object written last wins,
     * listed or not. So no object of the page tree may be written again after the place the xref names. Nor may it stand
     * anywhere with another generation number: readers differ on whether the last one or the highest number wins.
     *
     * @param  array<int, int>  $stands  object number => offset of its header, or of the object stream that holds it, above
     *                                   sixteen bits of generation number
     */
    private function sameWhenRebuilt(array $stands): void
    {
        foreach ($this->syntax->objectHeaders as $at => $key) {
            $number = PdfTokens::keyNumber($key);
            if (isset($stands[$number]) && ($at > $stands[$number] >> 16 || PdfTokens::keyGeneration($key) !== $stands[$number] % 65536)) {
                throw FileRefused::pdfUnreadable("object {$number} of the page tree is written again where readers differ on which one counts");
            }
        }
        foreach ($this->objectStreams as $at => $objects) {
            foreach (array_intersect_key($objects, $stands) as $number => $_) {
                if ($at > $stands[$number] >> 16) {
                    throw FileRefused::pdfUnreadable("object {$number} of the page tree is written again in an object stream no xref lists for it");
                }
            }
        }
    }

    /**
     * Where a reader finds each wanted object, as one whole number each (a file may list hundreds of thousands): the
     * entry kind in the two low bits, the offset or object stream above them; 0 for a free object. The newest section
     * group wins, in it an in-use entry before a free one, as in newestEntry(); but two in-use entries of one group that
     * name different places are TWO_PLACES, since readers differ on which one wins.
     *
     * @param  array<int, true>  $wanted
     * @param  array<int, array{int, int}>  $order
     * @return array<int, int> object number => place
     */
    private function places(array $wanted, array $order): array
    {
        [$places, $ranks] = [[], []];
        foreach ($this->xrefEntries() as [$kind, $number, $field, , $section]) {
            if (! isset($wanted[$number], $order[$section])) {
                continue;
            }
            $rank = 2 * $order[$section][0] + ($kind === 0 ? 1 : 0);
            $place = $kind === 0 ? 0 : ($field << 2) | $kind;
            if (! isset($ranks[$number]) || $rank < $ranks[$number]) {
                [$places[$number], $ranks[$number]] = [$place, $rank];
            } elseif ($rank === $ranks[$number] && $place !== $places[$number]) {
                $places[$number] = self::TWO_PLACES;
            }
        }

        return $places;
    }

    /**
     * The newest trailer's /Root (already resolved) must be a catalog dictionary this pass read, whose /Pages is a
     * reference that resolves the same way: a reader that finds no catalog or no page tree rebuilds the file.
     *
     * @param  array<int, array{int, int}>  $order
     * @param  array<int, list<array{int, int, int, int, int}>>  $listed
     * @param  list<int>  $headers
     * @param  array<int, int>  $streamAt
     * @return int the object key of the page tree's root
     */
    private function checkCatalog(array $order, array $listed, array $headers, array $streamAt): int
    {
        $root = $this->sectionDicts[(int) array_key_first($order)]['Root'] ?? [];
        $entry = self::newestEntry($listed[(int) ($root[0] ?? -1)] ?? [], $order);
        $pages = match ($entry[0] ?? 0) {
            1 => $this->syntax->catalogs[(int) self::firstAtOrAfter($headers, $entry[2])] ?? null,
            2 => $this->objectStreamCatalogs[$streamAt[$entry[2]] ?? -1][$entry[1]] ?? null,
            default => null,
        };
        if ($pages === null) {
            throw FileRefused::pdfUnreadable("the trailer's /Root is no catalog dictionary this check read");
        }
        if (count($pages) !== 3 || ! ctype_digit($pages[0]) || ! ctype_digit($pages[1]) || $pages[2] !== 'R') {
            throw FileRefused::pdfUnreadable("the catalog's /Pages is not a reference");
        }
        $target = self::newestEntry($listed[(int) $pages[0]] ?? [], $order);
        $resolves = match ($target[0] ?? 0) {
            1 => $target[3] === (int) $pages[1],
            2 => (int) $pages[1] === 0,
            default => false,
        };
        if (! $resolves) {
            throw FileRefused::pdfUnreadable("the catalog's /Pages ({$pages[0]} {$pages[1]} R) is no object this check read");
        }

        return PdfTokens::objectKey((int) $pages[0], (int) $pages[1]);
    }

    /**
     * Each object an open action names must be one PdfTokens::opens() allows, found where a reader finds it, and stand in
     * the file one time only: written twice, a reader that rebuilds the file may take the other one.
     *
     * @param  array<int, array{int, int}>  $order
     * @param  array<int, list<array{int, int, int, int, int}>>  $listed
     * @param  list<int>  $headers
     * @param  array<int, int>  $streamAt
     */
    private function checkOpenActions(array $order, array $listed, array $headers, array $streamAt): void
    {
        if (count($this->syntax->openActions) > PdfTokens::MAX_OPEN_ACTIONS) {
            throw FileRefused::activeContent();
        }
        if ($this->syntax->openActions === []) {
            return;
        }
        $written = array_fill_keys(array_column($this->syntax->openActions, 0), 0);
        foreach ($this->syntax->objectHeaders as $key) {
            $number = PdfTokens::keyNumber($key);
            if (isset($written[$number])) {
                $written[$number]++;
            }
        }
        foreach ($this->objectStreams as $objects) {
            foreach ($written as $number => $_) {
                $written[$number] += isset($objects[$number]) ? 1 : 0;
            }
        }
        foreach ($this->syntax->openActions as [$number, $generation]) {
            $entry = self::newestEntry($listed[$number] ?? [], $order);
            $allowed = $written[$number] === 1 && match ($entry[0] ?? 0) {
                1 => $entry[3] === $generation && self::holds($this->syntax->openings, (int) self::firstAtOrAfter($headers, $entry[2])),
                2 => $generation === 0 && self::holds($this->objectStreamOpenings[$streamAt[$entry[2]] ?? -1] ?? '', $entry[3]),
                default => false,
            };
            if (! $allowed) {
                throw FileRefused::activeContent();
            }
        }
    }

    /** Is $value one of the ascending numbers packed (J) in $packed? */
    private static function holds(string $packed, int $value): bool
    {
        [$low, $high, $wanted] = [0, intdiv(strlen($packed), 8), pack('J', $value)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $order = strcmp(substr($packed, 8 * $middle, 8), $wanted);
            if ($order === 0) {
                return true;
            }
            [$low, $high] = $order < 0 ? [$middle + 1, $high] : [$low, $middle];
        }

        return false;
    }

    /**
     * Xref sections in the order a reader reads them, from the last startxref along /Prev; a table's /XRefStm
     * stream belongs to the table's group, read right after it.
     *
     * @return array<int, array{int, int}> section offset => [group, place in the group]
     */
    private function sectionOrder(): array
    {
        $order = [];
        $next = $this->syntax->startxrefs[count($this->syntax->startxrefs) - 1];
        for ($group = 0; $next !== null; $group++) {
            $links = $this->sectionLinks[$next] ?? [];
            foreach (array_filter([$next, $links['XRefStm'] ?? null], is_int(...)) as $place => $section) {
                if (isset($order[$section])) {
                    throw FileRefused::pdfUnreadable('xref sections that point back at each other');
                }
                $order[$section] = [$group, $place];
            }
            $next = $links['Prev'] ?? null;
        }

        return $order;
    }

    /**
     * Where a reader finds object stream $number: the entry of the newest section group that lists it (in a group,
     * an in-use entry before a free one, the table before its /XRefStm). It must be in use, generation 0, and not
     * itself compressed.
     *
     * @param  list<array{int, int, int, int, int}>  $entries
     * @param  array<int, array{int, int}>  $order
     * @param  list<int>  $headers
     */
    private function objectStreamAt(int $number, array $entries, array $order, array $headers): int
    {
        $best = self::newestEntry($entries, $order);
        if ($best === null || $best[0] !== 1 || $best[3] !== 0) {
            throw FileRefused::pdfUnreadable("object stream {$number} is missing, free or itself compressed in the xref");
        }

        return (int) self::firstAtOrAfter($headers, $best[2]);
    }

    /**
     * The entry a reader uses for an object: from the newest section group that lists it; in a group an in-use
     * entry before a free one, the table before its /XRefStm. Entries outside the /Prev chain are not read.
     *
     * @param  list<array{int, int, int, int, int}>  $entries
     * @param  array<int, array{int, int}>  $order
     * @return array{int, int, int, int, int}|null
     */
    private static function newestEntry(array $entries, array $order): ?array
    {
        [$best, $bestRank] = [null, null];
        foreach ($entries as $entry) {
            if (! isset($order[$entry[4]])) {
                continue;
            }
            [$group, $place] = $order[$entry[4]];
            $rank = [$group, $entry[0] === 0 ? 1 : 0, $place];
            if ($bestRank === null || $rank < $bestRank) {
                [$best, $bestRank] = [$entry, $rank];
            }
        }

        return $best;
    }

    /**
     * Object references in the trailers a reader reads (newest first, along /Prev). The newest must name /Root;
     * /Root and /Info must be references wherever they appear.
     *
     * @param  array<int, array{int, int}>  $order
     * @return list<array{int, int, string}> [number, generation, key]
     */
    private function trailerReferences(array $order): array
    {
        $references = [];
        foreach (array_keys($order) as $at => $section) {
            $this->withinMemory();
            $dictionary = $this->sectionDicts[$section] ?? [];
            if ($at === 0 && ! isset($dictionary['Root'])) {
                throw FileRefused::pdfUnreadable('the newest trailer names no /Root');
            }
            foreach ($dictionary as $key => $value) {
                $reference = count($value) === 3 && ctype_digit($value[0]) && ctype_digit($value[1]) && $value[2] === 'R';
                if ($reference) {
                    if (! PdfTokens::isObject($value[0], $value[1])) {
                        throw FileRefused::pdfUnreadable("the trailer's /{$key} names an object number no reader has to take");
                    }
                    $references[] = [(int) $value[0], (int) $value[1], $key];
                } elseif ($key === 'Root' || $key === 'Info') {
                    throw FileRefused::pdfUnreadable("the trailer's /{$key} is not a reference");
                }
            }
        }

        return $references;
    }

    /** @return iterable<array{int, int, int, int, int}> [kind, number, offset or object stream, generation, section] */
    private function xrefEntries(): iterable
    {
        foreach ([$this->syntax->xrefLog, $this->xrefLog] as $log) {
            for ($at = 0, $end = strlen($log); $at < $end; $at += PdfTokens::ENTRY_BYTES) {
                if ($at % (1024 * PdfTokens::ENTRY_BYTES) === 0) {
                    $this->withinMemory();
                }
                $entry = unpack('Ckind/Nnumber/Nfield/ngeneration/Nsection', $log, $at);
                if ($entry !== false) {
                    yield [(int) $entry['kind'], (int) $entry['number'], (int) $entry['field'], (int) $entry['generation'], (int) $entry['section']];
                }
            }
        }
    }

    /**
     * The smallest and the largest value of a /Length object for each of its generations, over all its (already verified)
     * in-use xref entries: a stream must match both. No whole number, or the length of an object stream kept in an object
     * stream: refused.
     *
     * @param  list<array{int, int, int, int, int}>  $entries
     * @param  list<int>  $headers  sorted header offsets
     * @param  array<int, int>  $streamAt
     * @return array<int, array{int, int}>
     */
    private function lengthValues(int $number, array $entries, array $headers, array $streamAt): array
    {
        $values = [];
        foreach ($entries as [$kind, , $field, $generation]) {
            if ($kind === 2 && isset($this->plainLengths[$number])) {
                throw FileRefused::pdfUnreadable("object {$number}, the length of an object stream, is kept in an object stream");
            }
            if ($kind !== 0) {
                $value = ($kind === 1 ? $this->syntax->objectIntegers[(int) self::firstAtOrAfter($headers, $field)] ?? null
                    : $this->objectStreamIntegers[$streamAt[$field] ?? -1][$number] ?? null)
                    ?? throw FileRefused::pdfUnreadable("stream length object {$number} is not one direct whole number");
                // In an object stream the fourth field is the index; the generation there is always 0.
                $generation = $kind === 1 ? $generation : 0;
                [$least, $largest] = $values[$generation] ?? [$value, $value];
                $values[$generation] = [min($least, $value), max($largest, $value)];
            }
        }

        return $values;
    }

    /** The data runs to "endstream", so it may hold the length plus its end of line (CRLF at most). */
    private static function lengthMatches(int $raw, int $length): void
    {
        $gap = $raw - $length;
        if ($gap < 0 || $gap > 2) {
            throw FileRefused::pdfUnreadable('a stream length does not match its data');
        }
    }

    /** @param list<int> $sorted */
    private static function firstAtOrAfter(array $sorted, int $offset): ?int
    {
        [$low, $high] = [0, count($sorted)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($sorted[$middle] < $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $sorted[$low] ?? null;
    }

    /** @param array<string, list<string>> $entries */
    private function pointers(array $entries, ?int $section): void
    {
        foreach (['Prev', 'XRefStm'] as $key) {
            if (! isset($entries[$key])) {
                continue;
            }
            if (count($entries[$key]) !== 1 || ! ctype_digit($entries[$key][0])) {
                throw FileRefused::pdfUnreadable("/{$key} that is not a direct offset");
            }
            $this->sectionPointers[] = (int) $entries[$key][0];
            if ($section !== null) {
                $this->sectionLinks[$section][$key] = (int) $entries[$key][0];
            }
        }
    }

    private function advance(int $bytes): void
    {
        $this->buffer = substr($this->buffer, $bytes);
        $this->offset += $bytes;
    }

    private function fill(): void
    {
        $read = fread($this->source, self::CHUNK);
        if ($read === false || $read === '') {
            $this->eof = true;

            return;
        }
        $this->buffer .= $read;

        $seen = $this->readTail.$read;
        $at = strrpos($seen, 'startxref');
        if ($at !== false) {
            $this->lastStartxrefBytes = $this->readBytes - strlen($this->readTail) + $at;
        }
        $this->readBytes += strlen($read);
        $this->readTail = substr($seen, -8);
    }

    /**
     * PNG row filters (None, Sub, Up, Average, Paeth) with one byte per pixel, as xref streams use them. Works row
     * by row on strings: memory stays the size of the data.
     */
    private static function unpredictPng(string $data, int $columns): string
    {
        $stride = $columns + 1;
        if (strlen($data) % $stride !== 0) {
            throw FileRefused::pdfUnreadable('an xref stream with broken predictor rows');
        }
        $out = '';
        $above = str_repeat("\0", $columns);
        for ($at = 0, $end = strlen($data); $at < $end; $at += $stride) {
            $filter = ord($data[$at]);
            if ($filter > 4) {
                throw FileRefused::pdfUnreadable('an xref stream with an unknown PNG row filter');
            }
            $row = substr($data, $at + 1, $columns);
            for ($i = 0; $i < $columns && $filter !== 0; $i++) {
                $left = $i > 0 ? ord($row[$i - 1]) : 0;
                $up = ord($above[$i]);
                $upLeft = $i > 0 ? ord($above[$i - 1]) : 0;
                $row[$i] = chr((ord($row[$i]) + match ($filter) {
                    1 => $left,
                    2 => $up,
                    3 => intdiv($left + $up, 2),
                    default => self::paeth($left, $up, $upLeft),
                }) & 0xFF);
            }
            $out .= $row;
            $above = $row;
        }

        return $out;
    }

    private static function paeth(int $left, int $up, int $upLeft): int
    {
        $p = $left + $up - $upLeft;
        [$pa, $pb, $pc] = [abs($p - $left), abs($p - $up), abs($p - $upLeft)];

        return match (true) {
            $pa <= $pb && $pa <= $pc => $left,
            $pb <= $pc => $up,
            default => $upLeft,
        };
    }

    /**
     * @param  list<string>|null  $value
     * @return list<string> filter names without "/"; [] for none
     */
    private static function filters(?array $value): array
    {
        if ($value === null || $value === ['[', ']']) {
            return [];
        }
        if (count($value) === 1 && str_starts_with($value[0], '/')) {
            return [substr($value[0], 1)];
        }
        if (($value[0] ?? null) === '[' && end($value) === ']') {
            $names = array_slice($value, 1, -1);
            if (array_filter($names, fn (string $name): bool => ! str_starts_with($name, '/')) === []) {
                return array_map(fn (string $name): string => substr($name, 1), $names);
            }
        }

        throw FileRefused::pdfUnreadable('a stream filter is given by reference or in an unknown form');
    }

    /**
     * Filter parameters this check can read: null, one flat dictionary of direct values, or an array of those. The one
     * reference allowed is /JBIG2Globals.
     *
     * @param  list<string>  $value
     */
    private static function plainParameters(array $value): bool
    {
        if ($value === ['null']) {
            return true;
        }
        if (($value[0] ?? null) === '[' && end($value) === ']') {
            $items = array_slice($value, 1, -1);
            if (count($items) > self::MAX_FILTER_PARAMETERS) {
                return false;
            }
            while ($items !== []) {
                if ($items[0] === 'null') {
                    array_shift($items);

                    continue;
                }
                $close = array_search('>>', $items, true);
                if ($items[0] !== '<<' || ! is_int($close) || ! self::plainParameters(array_slice($items, 0, $close + 1))) {
                    return false;
                }
                $items = array_slice($items, $close + 1);
            }

            return true;
        }

        if (($value[0] ?? null) !== '<<' || end($value) !== '>>') {
            return false;
        }
        $inner = array_slice($value, 1, -1);
        // What the JBIG2 pictures of a scan share can only stand in a stream of its own, which is checked like any other.
        $shared = array_search('/JBIG2Globals', $inner, true);
        if (is_int($shared) && ($inner[$shared + 3] ?? '') === 'R') {
            array_splice($inner, $shared + 1, 3, ['null']);
        }

        return ! in_array('R', $inner, true) && ! in_array('<<', $inner, true) && ! in_array('[', $inner, true);
    }

    /**
     * The parameters of the filter at $index, [] for none. Beside a list of filters readers want a list of parameters, and
     * leave out one dictionary that stands there alone.
     *
     * @param  array<string, list<string>>  $entries
     * @return array<string, list<string>>
     */
    private static function parameters(array $entries, int $index): array
    {
        $alone = ($entries['Filter'][0] ?? '') === '[' && ($entries['DecodeParms'][0] ?? $entries['DP'][0] ?? '') !== '[';

        return $alone ? [] : self::allParameters($entries)[$index] ?? [];
    }

    /**
     * Every dictionary of filter parameters, in the order of the filters; plainParameters() has seen that they are flat.
     *
     * @param  array<string, list<string>>  $entries
     * @return list<array<string, list<string>>>
     */
    private static function allParameters(array $entries): array
    {
        [$all, $open] = [[], null];
        foreach ($entries['DecodeParms'] ?? $entries['DP'] ?? [] as $at => $token) {
            if ($token === '<<') {
                $open = $at;
            } elseif ($token === '>>' && $open !== null) {
                $all[] = PdfTokens::entries(array_slice($entries['DecodeParms'] ?? $entries['DP'] ?? [], $open + 1, $at - $open - 1));
                $open = null;
            } elseif ($token === 'null' && $open === null) {
                $all[] = [];
            }
        }

        return $all;
    }

    /**
     * A whole number from the stream's filter parameters (or from the dictionary itself); -1 when absent.
     *
     * @param  array<string, list<string>>  $entries
     */
    private static function number(array $entries, string $key, bool $inParameters = true): int
    {
        $source = $entries;
        if ($inParameters) {
            $parameters = $entries['DecodeParms'] ?? $entries['DP'] ?? [];
            if (($parameters[0] ?? null) === '[') {
                // One filter at most is decoded here, so a parameter array holds one entry: null or a dictionary.
                $parameters = array_slice($parameters, 1, -1);
                if ($parameters !== [] && $parameters !== ['null'] && ($parameters[0] !== '<<' || array_search('>>', $parameters, true) !== count($parameters) - 1)) {
                    throw FileRefused::pdfUnreadable('filter parameters that do not match the filters');
                }
            }
            $source = ($parameters[0] ?? null) === '<<' ? PdfTokens::entries(array_slice($parameters, 1, -1)) : [];
        }
        $value = $source[$key] ?? null;
        if ($value === null) {
            return -1;
        }

        return count($value) === 1 && ctype_digit($value[0])
            ? (int) $value[0]
            : throw FileRefused::pdfUnreadable("/{$key} that is not a whole number");
    }

    /**
     * @param  list<string>  $value  "[ n n ... ]"
     * @return list<int>
     */
    private static function integers(array $value, bool $bracketed): array
    {
        if ($bracketed && (($value[0] ?? null) !== '[' || end($value) !== ']')) {
            return [];
        }
        $numbers = [];
        foreach ($bracketed ? array_slice($value, 1, -1) : $value as $token) {
            if (! ctype_digit($token)) {
                throw FileRefused::pdfUnreadable('a list that should hold whole numbers');
            }
            $numbers[] = (int) $token;
        }

        return $numbers;
    }
}
