<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Reads PDF syntax the way a PDF reader does: comments and text strings are skipped as wholes, so a "/JS" or a
 * "1 0 obj" written inside a string or a comment can neither raise nor hide anything. Every name is checked
 * against the active-content list as it is read. Remembers the top-level dictionary that ends right before a
 * "stream" keyword, so the caller can decide how to read that stream.
 *
 * With $recordStructure (the file itself, not a stream's content) it also notes where each "N G obj" header
 * starts, every classic xref table, trailer dictionary and startxref value, for PdfActiveContent's xref check.
 *
 * Work is capped: 64 levels of nesting, 10,000 tokens in one dictionary or array, and $tokenLimit tokens in all.
 * Fed in pieces: read() stops before a token that may continue in the next piece (unless $final).
 */
final class PdfTokens
{
    /** Names that make a PDF do something on its own (spec/03 section 8.5 step 3, security review 12 Dec). */
    // Scripts, attached files and embedded media. /EF and /FileAttachment are listed because /Type /EmbeddedFile
    // is optional: a file spec's /EF key alone attaches a file. OpenAction and URI stay allowed (common in real
    // reports); a script behind OpenAction is still caught by /JS.
    public const array ACTIVE_NAMES = ['JavaScript', 'JS', 'EmbeddedFile', 'EmbeddedFiles', 'EF', 'FileAttachment',
        'Launch', 'AA', 'XFA', 'RichMedia', 'OnInstantiate', '3D', 'Rendition', 'Movie', 'Sound', 'SubmitForm',
        'ImportData', 'GoToE', 'GoToR'];

    /** Link schemes that run something or open a local file instead of a web page (security review 12 Dec). */
    public const array UNSAFE_URI_SCHEMES = ['javascript:', 'vbscript:', 'data:', 'file:'];

    /** Only the start of a /URI string is decoded: the scheme is all that is checked. */
    private const int URI_PREFIX_BYTES = 4096;

    public const int MAX_DEPTH = 64;

    public const int MAX_CONTAINER_TOKENS = 10_000;

    private const string WHITESPACE = "\0\t\n\f\r ";

    private const string ENDS_TOKEN = "\0\t\n\f\r ()<>[]{}/%";

    /**
     * The dictionary of the stream just found, as tokens; the caller takes it and sets it back to null.
     *
     * @var list<string>|null
     */
    public ?array $streamDictionary = null;

    /** Tokens read so far, and the most this instance may read (the caller shares one budget per file). */
    public int $tokenCount = 0;

    public int $tokenLimit = PHP_INT_MAX;

    /** Absolute file offset of $bytes[0] in the next read(), for the structure records. */
    public int $base = 0;

    /** Record size of $xrefLog: kind (C), number (N), offset or object stream (N), generation (n), section (N). */
    public const int ENTRY_BYTES = 15;

    /** Section value of entries whose xref section has no known offset. */
    public const int NO_SECTION = 0xFFFFFFFF;

    /** @var array<int, int> header offset => objectKey(number, generation) */
    public array $objectHeaders = [];

    /**
     * Header offset => where the plain whitespace right before it begins. A reader reading an object at an offset
     * skips whitespace first, so an xref offset anywhere in that run reaches the same header.
     *
     * @var array<int, int>
     */
    public array $headerLeadIn = [];

    /** @var array{int, int, int}|null [number, generation, offset] of the last object header read */
    public ?array $lastHeader = null;

    /** @var array<int, true> offsets of classic "xref" keywords */
    public array $xrefTables = [];

    /**
     * Classic xref entries, packed (see ENTRY_BYTES): a million rows stay a few MB, not hundreds of PHP arrays.
     * Kind 0 = free, 1 = in use.
     */
    public string $xrefLog = '';

    /** @var list<array{int|null, list<string>}> trailer dictionaries as tokens, with the offset of their xref table */
    public array $trailers = [];

    /** @var list<int> */
    public array $startxrefs = [];

    /** @var array<int, int> header offset => value, for objects that are one direct whole number ("N G obj 42 endobj") */
    public array $objectIntegers = [];

    private int $depth = 0;

    private int $arrayDepth = 0;

    private int $containerTokens = 0;

    /** @var list<string> */
    private array $tokens = [];

    /** @var list<string>|null the top-level dictionary that just closed, while nothing but space follows it */
    private ?array $closed = null;

    /** @var list<array{string, int, int}> the last two words at the top level, with their offsets and lead-in */
    private array $recent = [];

    /** The last whitespace run read, as absolute offsets [start, end), so a run split across reads joins up. */
    private int $spaceFrom = -1;

    private int $spaceTo = -1;

    /** Offset of the classic xref table being read, row by row; null outside one. */
    private ?int $tableAt = null;

    /** @var list<string> words of the row (or subsection header) being read */
    private array $tableRow = [];

    private int $tableRemaining = 0;

    private int $tableNumber = 0;

    private ?int $trailerSection = null;

    private bool $awaitTrailer = false;

    private bool $awaitStartxref = false;

    /** The last token was the name /URI: a string after it is a link address. */
    private bool $uriNext = false;

    /**
     * @param  bool  $recordStructure  the file itself: note object headers, xref tables, trailers, startxref
     * @param  bool  $pageContent  page content: inline image data ("ID" to "EI") is data, not syntax
     * @param  bool  $encryptionOnly  look for /Encrypt only; active names are left to the full pass
     */
    public function __construct(
        private readonly bool $recordStructure = false,
        private readonly bool $pageContent = false,
        private readonly bool $encryptionOnly = false,
    ) {}

    /**
     * Reads from $at. Returns where it stopped: the end of $bytes, the start of a token that may go on in the next
     * piece (only when not $final), or just past the "stream" keyword and its end of line ($streamDictionary set).
     *
     * @throws FileRefused active content, or syntax that cannot be read safely
     */
    public function read(string $bytes, int $at, bool $final): int
    {
        $length = strlen($bytes);
        while ($at < $length) {
            $char = $bytes[$at];

            if (str_contains(self::WHITESPACE, $char)) {
                if ($this->spaceTo !== $this->base + $at) {
                    $this->spaceFrom = $this->base + $at;
                }
                $at += strspn($bytes, self::WHITESPACE, $at);
                $this->spaceTo = $this->base + $at;

                continue;
            }

            if ($char === '%') {
                $end = $at + strcspn($bytes, "\r\n", $at);
                if ($end >= $length && ! $final) {
                    return $at;
                }
                $this->spend();
                $at = $end;

                continue;
            }

            if ($char === '(') {
                $end = self::stringEnd($bytes, $at);
                if ($end === null) {
                    return $final ? throw FileRefused::pdfUnreadable('a text string is never closed') : $at;
                }
                if ($this->uriNext) {
                    self::checkUri(self::literal(substr($bytes, $at + 1, min($end - $at - 2, self::URI_PREFIX_BYTES))));
                }
                $this->value('(string)');
                $at = $end;

                continue;
            }

            if ($char === '<' || $char === '>') {
                if ($at + 1 >= $length && ! $final) {
                    return $at;
                }
                if (($bytes[$at + 1] ?? '') === $char) {
                    $char === '<' ? $this->open() : $this->close();
                    $at += 2;

                    continue;
                }
                if ($char === '<') {
                    $end = strpos($bytes, '>', $at);
                    if ($end === false) {
                        return $final ? throw FileRefused::pdfUnreadable('a hex string is never closed') : $at;
                    }
                    if ($this->uriNext) {
                        self::checkUri(self::hex(substr($bytes, $at + 1, min($end - $at - 1, 2 * self::URI_PREFIX_BYTES))));
                    }
                    $this->value('<hex>');
                    $at = $end + 1;

                    continue;
                }
                $this->spend();
                $at++;

                continue;
            }

            if ($char === '/') {
                $size = strcspn($bytes, self::ENDS_TOKEN, $at + 1);
                if ($at + 1 + $size >= $length && ! $final) {
                    return $at;
                }
                $name = self::decodeName(substr($bytes, $at + 1, $size));
                if ($name === 'Encrypt') {
                    // Encrypted strings and streams can not be read by this check.
                    throw FileRefused::pdfEncrypted();
                }
                if (! $this->encryptionOnly && in_array($name, self::ACTIVE_NAMES, true)) {
                    throw FileRefused::activeContent();
                }
                $this->value('/'.$name);
                $this->uriNext = $name === 'URI';
                $at += 1 + $size;

                continue;
            }

            if ($char === '[' || $char === ']') {
                $this->value($char);
                $char === '[' ? $this->nest(1) : $this->nest(-1);
                $at++;

                continue;
            }

            if (str_contains('{})', $char)) {
                $this->value($char);
                $at++;

                continue;
            }

            $size = strcspn($bytes, self::ENDS_TOKEN, $at);
            if ($at + $size >= $length && ! $final) {
                return $at;
            }
            $word = substr($bytes, $at, $size);

            if ($word === 'stream') {
                $dataAt = $at + $size;
                // The keyword ends with CRLF or LF (a lone CR is tolerated); a CR at the end may still have its LF coming.
                if (($dataAt >= $length || ($bytes[$dataAt] === "\r" && $dataAt + 1 >= $length)) && ! $final) {
                    return $at;
                }
                if ($this->depth !== 0 || $this->arrayDepth !== 0 || $this->closed === null) {
                    throw FileRefused::pdfUnreadable('a stream without its dictionary');
                }
                $this->spend();
                $dataAt += match (true) {
                    substr($bytes, $dataAt, 2) === "\r\n" => 2,
                    in_array($bytes[$dataAt] ?? '', ["\n", "\r"], true) => 1,
                    default => 0,
                };
                $this->streamDictionary = $this->closed;
                $this->closed = null;
                $this->recent = [];

                return $dataAt;
            }

            if ($word === 'ID' && $this->pageContent) {
                // Inline image in page content: its bytes run to the "EI" operator and are data, not syntax.
                $dataAt = $at + $size + 1;
                if ($dataAt > $length
                    || preg_match('/\sEI(?=[\0\t\n\f\r \/\[<(%]|$)/', $bytes, $end, PREG_OFFSET_CAPTURE, $dataAt) !== 1) {
                    return $final ? throw FileRefused::pdfUnreadable('an inline image never ends') : $at;
                }
                $this->value('ID');
                $at = $end[0][1] + 3;

                continue;
            }

            $this->word($word, $this->base + $at);
            $at += $size;
        }

        return $at;
    }

    /** "#xx" escapes decoded, as a reader sees the name. */
    public static function decodeName(string $raw): string
    {
        return (string) preg_replace_callback(
            '/#([0-9A-Fa-f]{2})/',
            fn (array $hex): string => chr((int) hexdec($hex[1]) & 0xFF),
            $raw,
        );
    }

    private function word(string $word, int $offset): void
    {
        if ($this->uriNext && ctype_digit($word)) {
            throw FileRefused::pdfUnreadable('a link address given by reference');
        }
        $topLevel = $this->depth === 0 && $this->arrayDepth === 0;

        if ($this->recordStructure && $topLevel) {
            if ($this->tableAt !== null) {
                $this->spend();
                $this->tableWord($word);

                return;
            }
            if ($this->awaitStartxref) {
                $this->awaitStartxref = false;
                $this->startxrefs[] = ctype_digit($word) ? (int) $word : throw FileRefused::pdfUnreadable('startxref without an offset');
            }

            if ($word === 'xref') {
                $this->spend();
                $this->xrefTables[$offset] = true;
                [$this->tableAt, $this->tableRow, $this->tableRemaining] = [$offset, [], 0];

                return;
            }
            if ($word === 'startxref') {
                $this->awaitStartxref = true;
            } elseif ($word === 'trailer') {
                [$this->awaitTrailer, $this->trailerSection] = [true, null];
            } elseif ($word === 'obj') {
                $this->objectHeader();
            } elseif ($word === 'endobj') {
                // "obj 42 endobj" with nothing else between: the object is one direct whole number.
                if ($this->lastHeader !== null && count($this->recent) === 2 && $this->recent[0][0] === 'obj'
                    && ctype_digit($this->recent[1][0])) {
                    $this->objectIntegers[$this->lastHeader[2]] = (int) $this->recent[1][0];
                }
                $this->lastHeader = null;
            }
        }

        $this->value($word, word: true);
        if ($topLevel) {
            $leadIn = $this->spaceTo === $offset ? $this->spaceFrom : $offset;
            $this->recent = [...array_slice($this->recent, -1), [$word, $offset, $leadIn]];
        }
    }

    /** One number per object: generation in the low 16 bits. */
    public static function objectKey(int $number, int $generation): int
    {
        return $number * 65536 + $generation;
    }

    /** One packed xref entry (see ENTRY_BYTES); values that can not be real offsets or numbers are refused. */
    public static function xrefEntry(int $kind, int $number, int $field, int $generation, int $section): string
    {
        if ($number > 0xFFFFFFFF || $field > 0xFFFFFFFF || $generation > 0xFFFF) {
            throw FileRefused::pdfUnreadable('an xref entry with values out of range');
        }

        return pack('CNNnN', $kind, $number, $field, $generation, $section);
    }

    private function objectHeader(): void
    {
        if (count($this->recent) === 2 && ctype_digit($this->recent[0][0]) && ctype_digit($this->recent[1][0])
            && strlen($this->recent[0][0]) <= 10 && strlen($this->recent[1][0]) <= 5) {
            [[$number, $offset], [$generation]] = $this->recent;
            if ((int) $number > 0xFFFFFFFF || (int) $generation > 0xFFFF) {
                return;
            }
            $this->objectHeaders[$offset] = self::objectKey((int) $number, (int) $generation);
            $this->headerLeadIn[$offset] = $this->recent[0][2];
            $this->lastHeader = [(int) $number, (int) $generation, $offset];
        }
    }

    /** A classic xref table, word by word: subsection headers "first count", then "offset generation n|f" rows. */
    private function tableWord(string $word): void
    {
        $section = (int) $this->tableAt;
        if ($this->tableRemaining === 0) {
            if ($this->tableRow === [] && $word === 'trailer') {
                [$this->tableAt, $this->awaitTrailer, $this->trailerSection] = [null, true, $section];

                return;
            }
            $this->tableRow[] = ctype_digit($word) && strlen($word) <= 10 ? $word : throw FileRefused::pdfUnreadable('a broken xref table');
            if (count($this->tableRow) === 2) {
                [$this->tableNumber, $this->tableRemaining, $this->tableRow] = [(int) $this->tableRow[0], (int) $this->tableRow[1], []];
            }

            return;
        }

        $this->tableRow[] = $word;
        if (count($this->tableRow) < 3) {
            return;
        }
        [$offset, $generation, $kind] = $this->tableRow;
        if (! ctype_digit($offset) || ! ctype_digit($generation) || strlen($offset) > 10 || strlen($generation) > 5
            || ! in_array($kind, ['n', 'f'], true)) {
            throw FileRefused::pdfUnreadable('a broken xref table');
        }
        // A free entry's fields are unused (some writers put generation 65536 on object 0): only in-use ones count.
        $this->xrefLog .= $kind === 'n'
            ? self::xrefEntry(1, $this->tableNumber, (int) $offset, (int) $generation, $section)
            : self::xrefEntry(0, $this->tableNumber, 0, 0, $section);
        [$this->tableRow, $this->tableNumber, $this->tableRemaining] = [[], $this->tableNumber + 1, $this->tableRemaining - 1];
    }

    private function spend(): void
    {
        if (++$this->tokenCount > $this->tokenLimit) {
            throw FileRefused::pdfUnreadable('too many tokens');
        }
    }

    private function nest(int $step): void
    {
        if ($step < 0) {
            $this->arrayDepth = max(0, $this->arrayDepth - 1);
        } else {
            $this->arrayDepth++;
        }
        if ($this->depth + $this->arrayDepth > self::MAX_DEPTH) {
            throw FileRefused::pdfUnreadable('nesting deeper than '.self::MAX_DEPTH.' levels');
        }
        if ($this->depth === 0 && $this->arrayDepth === 0) {
            $this->containerTokens = 0;
        }
    }

    private function open(): void
    {
        $this->spend();
        $this->uriNext = false;
        if ($this->tableAt !== null) {
            throw FileRefused::pdfUnreadable('a broken xref table');
        }
        if ($this->depth === 0) {
            $this->tokens = [];
            if ($this->arrayDepth === 0) {
                // "N G << >> obj" is no object header.
                $this->recent = [];
            }
        } else {
            $this->containerToken('<<');
        }
        $this->depth++;
        $this->closed = null;
        if ($this->depth + $this->arrayDepth > self::MAX_DEPTH) {
            throw FileRefused::pdfUnreadable('nesting deeper than '.self::MAX_DEPTH.' levels');
        }
    }

    private function close(): void
    {
        $this->spend();
        if ($this->depth === 0) {
            $this->closed = null;

            return;
        }
        $this->depth--;
        if ($this->depth === 0) {
            $this->closed = $this->tokens;
            if ($this->awaitTrailer && $this->recordStructure && $this->arrayDepth === 0) {
                $this->trailers[] = [$this->trailerSection, $this->tokens];
                [$this->awaitTrailer, $this->trailerSection] = [false, null];
            }
            if ($this->arrayDepth === 0) {
                $this->containerTokens = 0;
            }
        } else {
            $this->containerToken('>>');
        }
    }

    private function value(string $token, bool $word = false): void
    {
        $this->spend();
        $this->uriNext = false;
        if ($this->tableAt !== null) {
            throw FileRefused::pdfUnreadable('a broken xref table');
        }
        if ($this->awaitStartxref && ! $word) {
            throw FileRefused::pdfUnreadable('startxref without an offset');
        }
        if ($this->depth === 0 && $this->arrayDepth === 0 && ! $word) {
            // A name, string or bracket between "N G" and "obj" means it is not an object header.
            $this->recent = [];
        }
        if ($this->depth > 0 || $this->arrayDepth > 0 || $token === '[') {
            $this->containerToken($token);
        }
        if ($this->depth === 0) {
            $this->closed = null;
        }
    }

    private function containerToken(string $token): void
    {
        if (++$this->containerTokens > self::MAX_CONTAINER_TOKENS) {
            throw FileRefused::pdfUnreadable('a dictionary or array with more than '.self::MAX_CONTAINER_TOKENS.' items');
        }
        if ($this->depth > 0) {
            $this->tokens[] = $token;
        }
    }

    /**
     * Refuses a link address whose scheme runs a script, carries a document, or opens a local file. Leading
     * whitespace and control bytes are skipped and tabs and line ends dropped, as URL parsers do; a UTF-16BE
     * string (byte order mark FE FF) is read as text.
     */
    private static function checkUri(string $uri): void
    {
        if (str_starts_with($uri, "\xFE\xFF")) {
            $text = '';
            foreach (str_split(substr($uri, 2), 2) as $unit) {
                $text .= strlen($unit) === 2 && $unit[0] === "\0" ? $unit[1] : '?';
            }
            $uri = $text;
        }
        if (str_starts_with($uri, "\xEF\xBB\xBF")) {
            $uri = substr($uri, 3);
        }
        $uri = strtolower(str_replace(["\t", "\n", "\r"], '', ltrim($uri, implode('', array_map(chr(...), range(0, 32))))));
        foreach (self::UNSAFE_URI_SCHEMES as $scheme) {
            if (str_starts_with($uri, $scheme)) {
                throw FileRefused::activeContent();
            }
        }
    }

    /** The bytes of a literal string's content (without its parentheses): escapes, octal codes, line joins. */
    private static function literal(string $raw): string
    {
        return (string) preg_replace_callback(
            '/\\\\(?:([0-7]{1,3})|(\r\n|\r|\n)|(.))/s',
            fn (array $match): string => match (true) {
                $match[1] !== '' => chr(octdec($match[1]) & 0xFF),
                $match[2] !== '' => '',
                default => match ($match[3]) {
                    'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f",
                    default => $match[3],
                },
            },
            $raw,
        );
    }

    /** The bytes of a hex string's content: whitespace ignored, a missing last digit read as 0. */
    private static function hex(string $raw): string
    {
        $digits = (string) preg_replace('/[^0-9A-Fa-f]/', '', $raw);
        if (strlen($digits) % 2 === 1) {
            $digits .= '0';
        }

        return (string) hex2bin($digits);
    }

    /** Offset just after the ")" that closes the string opened at $at; strings nest and "\" escapes one byte. */
    private static function stringEnd(string $bytes, int $at): ?int
    {
        $length = strlen($bytes);
        $depth = 0;
        while ($at < $length) {
            $at += strcspn($bytes, '\\()', $at);
            if ($at >= $length) {
                return null;
            }
            match ($bytes[$at]) {
                '\\' => $at++,
                '(' => $depth++,
                default => $depth--,
            };
            $at++;
            if ($depth === 0) {
                return $at;
            }
        }

        return null;
    }
}
