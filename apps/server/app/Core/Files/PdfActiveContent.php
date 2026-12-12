<?php

declare(strict_types=1);

namespace App\Core\Files;

use InflateContext;

/**
 * Refuses PDFs that carry active content (spec/03 section 8.5 step 3; list in PdfTokens::ACTIVE_NAMES) and PDFs
 * it cannot check fully. One pass over the file:
 *  - the plain syntax is read by PdfTokens (strings and comments skipped as wholes, every name checked);
 *  - an object stream (/Type /ObjStm, or any stream with /First: readers parse those as objects) is decoded and
 *    read the same way: that is where compressed dictionaries hide;
 *  - other FlateDecode streams are decoded (a broken or oversized one is refused) but not read for names: page
 *    content, fonts and XRef data hold no dictionaries, and reading binary as names would refuse honest files;
 *  - image streams stay as they are; any other filter on a non-image stream is refused (fail closed).
 * Decoding is capped per stream and per file, fed in small slices, so a zip bomb stops at the cap.
 */
final class PdfActiveContent
{
    public const int STREAM_CAP_BYTES = 32 * 1048576;

    public const int TOTAL_CAP_BYTES = 64 * 1048576;

    private const array FLATE = ['FlateDecode', 'Fl'];

    private const array IMAGE_ONLY_FILTERS = ['DCTDecode', 'JPXDecode', 'CCITTFaxDecode', 'JBIG2Decode'];

    private const int CHUNK = 65536;

    // At most this many compressed bytes go into zlib at once, so one call can not produce more than a few MB.
    private const int INFLATE_SLICE = 4096;

    // A single plain token (string, comment, word) longer than this is refused rather than buffered on.
    private const int MAX_TOKEN_BYTES = 8 * 1048576;

    private const int SKIP = 0;

    private const int INFLATE = 1;

    private const int INFLATE_AND_READ = 2;

    private const int READ_RAW = 3;

    private string $buffer = '';

    private bool $eof = false;

    private int $decodedTotal = 0;

    private int $mode = self::SKIP;

    private ?InflateContext $inflate = null;

    private int $streamDecoded = 0;

    private int $streamRaw = 0;

    private string $collected = '';

    /** @param resource $source */
    private function __construct(private $source) {}

    /**
     * @param  resource  $stream  read from its current position to the end; the caller rewinds
     * @return FileRefused|null the refusal to throw, or null when the PDF is clean
     */
    public static function check($stream): ?FileRefused
    {
        try {
            (new self($stream))->run();

            return null;
        } catch (FileRefused $refused) {
            return $refused;
        }
    }

    private function run(): void
    {
        $syntax = new PdfTokens;
        $at = 0;
        while (true) {
            $at = $syntax->read($this->buffer, $at, $this->eof);

            if ($syntax->streamDictionary !== null) {
                $dictionary = $syntax->streamDictionary;
                $syntax->streamDictionary = null;
                $this->buffer = substr($this->buffer, $at);
                $at = 0;
                $this->readStream($dictionary);

                continue;
            }
            if ($this->eof) {
                return;
            }

            $this->buffer = substr($this->buffer, $at);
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
        $entries = self::entries($dictionary);
        $this->startStream($entries);

        // The data ends at the first "endstream"; the last bytes are held back in case the keyword is split.
        while (true) {
            $end = strpos($this->buffer, 'endstream');
            if ($end !== false) {
                $this->feed(substr($this->buffer, 0, $end));
                $this->buffer = substr($this->buffer, $end + strlen('endstream'));
                break;
            }
            if ($this->eof) {
                throw FileRefused::pdfUnreadable('a stream is never closed');
            }
            if (strlen($this->buffer) > 8) {
                $this->feed(substr($this->buffer, 0, -8));
                $this->buffer = substr($this->buffer, -8);
            }
            $this->fill();
        }

        // A direct /Length must agree with where "endstream" is (up to its end of line): otherwise a reader that
        // trusts /Length would see other bytes as objects than this check did.
        $length = $entries['Length'] ?? null;
        if ($length !== null && count($length) === 1 && ctype_digit($length[0])) {
            $gap = $this->streamRaw - (int) $length[0];
            if ($gap < 0 || $gap > 2) {
                throw FileRefused::pdfUnreadable('a stream length does not match its data');
            }
        }

        $this->finishStream();
    }

    /** @param array<string, list<string>> $entries */
    private function startStream(array $entries): void
    {
        $objectStream = ($entries['Type'] ?? null) === ['/ObjStm'] || isset($entries['First']);
        $image = ($entries['Subtype'] ?? null) === ['/Image'];
        $filters = self::filters($entries['Filter'] ?? null);

        $this->streamDecoded = 0;
        $this->streamRaw = 0;
        $this->collected = '';
        $this->inflate = null;

        $this->mode = match (true) {
            $image && ! $objectStream => self::SKIP,
            $filters === [] => $objectStream ? self::READ_RAW : self::SKIP,
            ! $objectStream && array_diff($filters, self::IMAGE_ONLY_FILTERS) === [] => self::SKIP,
            count($filters) === 1 && in_array($filters[0], self::FLATE, true) => $objectStream ? self::INFLATE_AND_READ : self::INFLATE,
            default => throw FileRefused::pdfUnreadable(
                ($objectStream ? 'an object stream' : 'a stream').' uses a filter other than FlateDecode',
            ),
        };

        if ($this->mode === self::INFLATE_AND_READ && self::hasPredictor($entries['DecodeParms'] ?? [])) {
            throw FileRefused::pdfUnreadable('an object stream uses a predictor');
        }
        if ($this->mode === self::INFLATE || $this->mode === self::INFLATE_AND_READ) {
            $context = inflate_init(ZLIB_ENCODING_DEFLATE);
            $this->inflate = $context !== false ? $context : throw FileRefused::pdfUnreadable('zlib is not available');
        }
    }

    private function feed(string $data): void
    {
        $this->streamRaw += strlen($data);

        if ($this->mode === self::READ_RAW) {
            $this->decoded($data);

            return;
        }
        if ($this->inflate === null) {
            return;
        }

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

    private function finishStream(): void
    {
        if ($this->inflate !== null && inflate_get_status($this->inflate) !== ZLIB_STREAM_END) {
            $out = @inflate_add($this->inflate, '', ZLIB_FINISH);
            if ($out === false || inflate_get_status($this->inflate) !== ZLIB_STREAM_END) {
                throw FileRefused::pdfUnreadable('compressed data is cut off');
            }
            $this->decoded($out);
        }

        if ($this->mode === self::INFLATE_AND_READ || $this->mode === self::READ_RAW) {
            $objects = new PdfTokens;
            $objects->read($this->collected, 0, final: true);
            if ($objects->streamDictionary !== null) {
                throw FileRefused::pdfUnreadable('a stream inside an object stream');
            }
        }

        $this->inflate = null;
        $this->collected = '';
    }

    private function decoded(string $bytes): void
    {
        $this->streamDecoded += strlen($bytes);
        $this->decodedTotal += strlen($bytes);
        if ($this->streamDecoded > self::STREAM_CAP_BYTES || $this->decodedTotal > self::TOTAL_CAP_BYTES) {
            throw FileRefused::pdfUnreadable('compressed data grows past the safe limit');
        }
        if ($this->mode === self::INFLATE_AND_READ || $this->mode === self::READ_RAW) {
            $this->collected .= $bytes;
        }
    }

    private function fill(): void
    {
        $read = fread($this->source, self::CHUNK);
        if ($read === false || $read === '') {
            $this->eof = true;

            return;
        }
        $this->buffer .= $read;
    }

    /**
     * The top-level entries of a dictionary: key (without "/") => its value tokens. A key given twice is refused:
     * readers differ on which one wins.
     *
     * @param  list<string>  $tokens
     * @return array<string, list<string>>
     */
    private static function entries(array $tokens): array
    {
        $entries = [];
        $count = count($tokens);
        $at = 0;
        while ($at < $count) {
            $key = $tokens[$at];
            if (! str_starts_with($key, '/')) {
                throw FileRefused::pdfUnreadable('a stream dictionary that is not key and value pairs');
            }
            $key = substr($key, 1);
            if (isset($entries[$key])) {
                throw FileRefused::pdfUnreadable("a stream dictionary names /{$key} twice");
            }
            $at++;
            $size = self::valueSize($tokens, $at);
            $entries[$key] = array_slice($tokens, $at, $size);
            $at += $size;
        }

        return $entries;
    }

    /** @param list<string> $tokens */
    private static function valueSize(array $tokens, int $at): int
    {
        $first = $tokens[$at] ?? null;
        if ($first === null) {
            throw FileRefused::pdfUnreadable('a stream dictionary key without a value');
        }

        $pairs = ['[' => ']', '<<' => '>>'];
        if (isset($pairs[$first])) {
            $depth = 0;
            for ($i = $at; $i < count($tokens); $i++) {
                $depth += match ($tokens[$i]) {
                    '[', '<<' => 1,
                    ']', '>>' => -1,
                    default => 0,
                };
                if ($depth === 0) {
                    return $i - $at + 1;
                }
            }
            throw FileRefused::pdfUnreadable('a stream dictionary value is never closed');
        }

        // An indirect reference "12 0 R" is one value of three tokens.
        if (ctype_digit($first) && ctype_digit($tokens[$at + 1] ?? '') && ($tokens[$at + 2] ?? null) === 'R') {
            return 3;
        }

        return 1;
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

    /** @param list<string> $decodeParms */
    private static function hasPredictor(array $decodeParms): bool
    {
        $at = array_search('/Predictor', $decodeParms, true);

        return is_int($at) && (int) ($decodeParms[$at + 1] ?? '1') > 1;
    }
}
