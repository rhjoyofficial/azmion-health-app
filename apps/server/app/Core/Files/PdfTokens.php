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
 * In object syntax (all but page content) brackets must match: a "]" or ">>" that closes nothing open, a lone ">",
 * "{", "}" or ")", a structure keyword inside an open dictionary or array, or one left open at the end is refused.
 * In the file itself, every string and comment is searched for hidden structure (PdfHiddenStructure), and every
 * catalog dictionary is noted with its /Pages value.
 *
 * Work is capped: 64 levels of nesting, 10,000 tokens in one dictionary or array, $objectLimit objects in object streams,
 * $tokenLimit tokens in all and $memoryLimit bytes of memory. Fed in pieces: read() stops before a token that may continue in the next piece (unless
 * $final); the next read() must start at that token, and goes on searching for its end where this one stopped, so the
 * work grows with the size of a long text, not with its square.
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

    /** What the file does when it is opened. Where the pages are counted (PdfPageCount) it may only go to a place: opens(). */
    private const string OPEN_ACTION = 'OpenAction';

    /** Different objects the open actions of one file may name; each saved version may bring its own. */
    public const int MAX_OPEN_ACTIONS = 100;

    /**
     * The only link schemes allowed (security review 12 Dec): anything else (javascript:, data:, file:, a share, a
     * bare path) may run something or open a local file, and counts as active content.
     */
    public const array ALLOWED_LINK_SCHEMES = ['http:', 'https:', 'mailto:', 'tel:'];

    /** Dictionary keys whose value is a link address: an action's /URI, a URI dictionary's /Base. */
    private const array LINK_KEYS = ['URI', 'Base'];

    /** A link text longer than this is refused unchecked. */
    private const int MAX_LINK_BYTES = 65536;

    public const int MAX_DEPTH = 64;

    public const int MAX_CONTAINER_TOKENS = 10_000;

    /** In all object streams of a file together: each object costs memory until the end. */
    public const int MAX_STREAM_OBJECTS = 100_000;

    private const string WHITESPACE = "\0\t\n\f\r ";

    private const string ENDS_TOKEN = "\0\t\n\f\r ()<>[]{}/%";

    /** In the plain file: each costs memory until the end, and no honest document comes near. */
    private const int MAX_OBJECTS = 200_000;

    /**
     * The highest object number the file format promises readers will take (ISO 32000-1, annex C). It bounds the time too:
     * PHP finds a whole-number key by its low bits, so a file free to name any number could give 100,000 objects one place
     * in a list, and every look-up would walk them all.
     */
    public const int MAX_OBJECT_NUMBER = 8_388_607;

    private const int MAX_GENERATION = 0xFFFF;

    /** White space to PDFium (Chrome, Edge), ordinary bytes to the file spec and to other readers. */
    private const string ENDS_TOKEN_IN_PDFIUM = "\x80\xFF";

    /** No name or word this check acts on is longer; more is never copied. */
    private const int MAX_NAME_BYTES = 1024;

    private const int MAX_WORD_BYTES = 1048576;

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

    /**
     * One frame per open dictionary or array: [is a dictionary, expects a key next, key of the value being read].
     * Keys and values are told apart, so /URI as a key is known from /URI as an action type.
     *
     * @var list<array{bool, bool, string|null}>
     */
    private array $frames = [];

    /**
     * Catalog dictionaries read, by the object they are the value of (header offset in the file; their own offset
     * in an object stream's content) => the tokens of their /Pages value ([] when there is none).
     *
     * @var array<int, list<string>>
     */
    public array $catalogs = [];

    /**
     * With $pageFacts on: the dictionary of every object => what it means for the page count, keyed as $catalogs is.
     *
     * @var array<int, int|array{bool, string|null, int|null}>
     */
    public array $facts = [];

    /**
     * With $pageFacts on: the objects an /OpenAction names, to be resolved once the xref is checked.
     *
     * @var array<string, array{int, int}> "number generation" => both
     */
    public array $openActions = [];

    /** With $pageFacts on, in the file itself: header offsets of the objects opens() allows, packed (J), ascending. */
    public string $openings = '';

    /** The same while an object is read: '' nothing yet, 'D' one value opens() allows, anything else is not. */
    private string $kind = '';

    /** The file calls itself linearized: some readers then start at its first xref section, not at the last startxref. */
    public bool $linearized = false;

    /** @var list<int> offsets of the startxref keywords recorded in */
    public array $startxrefAt = [];

    /** Keywords that can not stand inside a dictionary or array. */
    private const array STRUCTURE_WORDS = ['obj', 'endobj', 'xref', 'trailer', 'startxref', 'endstream'];

    /** See $catalogs: the object the top-level dictionary being read belongs to. */
    private ?int $dictionaryOf = null;

    /**
     * Object stream content only: every top-level token in order, packed as offset (N) and kind (a: "d" a whole
     * number, "R" the reference keyword, "D" a value opens() allows, "o" anything else), five bytes each, so the stream's
     * header can be matched to where its objects really start.
     */
    public string $topLevel = '';

    /** Offset of the token being read. */
    private int $tokenAt = 0;

    private readonly bool $objectStream;

    /** The last token was the name /URI or /Base. */
    private bool $afterLinkName = false;

    /** Of the token the last piece cut: how many bytes were searched for its end, and the "(" open there. */
    private int $cutSearched = 0;

    private int $cutDepth = 0;

    /**
     * Page content only: the offset of the token from where the bytes cannot be page content (a text or an inline image
     * that never ends, nesting or a list past its cap); null while they can.
     */
    public ?int $brokenAt = null;

    /**
     * With $pageFacts on, in the file itself: every /Root value a top-level dictionary names (trailers, xref streams, and
     * any other: a reader that rebuilds the file takes a dictionary that stands alone for a trailer).
     *
     * @var array<string, true>
     */
    public array $roots = [];

    /** Object stream content: dictionaries at the top level so far, and the most (the caller shares one cap per file). */
    private int $streamObjects = 0;

    public int $objectLimit = self::MAX_STREAM_OBJECTS;

    /** The most memory_get_usage() may say while tokens are read (the caller shares one limit per file). */
    public int $memoryLimit = PHP_INT_MAX;

    /** Object syntax (the file, object streams): brackets must match. Page content is another language. */
    private readonly bool $strict;

    /**
     * @param  bool  $recordStructure  the file itself: note object headers, xref tables, trailers, startxref
     * @param  bool  $pageContent  page content: inline image data ("ID" to "EI") is data, not syntax
     * @param  bool  $encryptionOnly  look for /Encrypt only; active names are left to the full pass
     * @param  bool  $pageFacts  the pages are counted: note $facts, and judge what an open action does
     */
    public function __construct(
        private readonly bool $recordStructure = false,
        private readonly bool $pageContent = false,
        private readonly bool $encryptionOnly = false,
        private readonly bool $pageFacts = false,
    ) {
        $this->strict = ! $pageContent;
        $this->objectStream = ! $recordStructure && ! $pageContent && ! $encryptionOnly;
    }

    /**
     * After the last read: object syntax must have closed every dictionary and array.
     *
     * @throws FileRefused
     */
    public function finish(): void
    {
        if ($this->strict && $this->frames !== []) {
            throw FileRefused::pdfUnreadable('a dictionary or array that is never closed');
        }
    }

    /**
     * Reads from $at. Returns where it stopped: the end of $bytes, the start of a token that may go on in the next
     * piece (only when not $final), or just past the "stream" keyword and its end of line ($streamDictionary set).
     *
     * @throws FileRefused active content, or syntax that cannot be read safely
     */
    public function read(string $bytes, int $at, bool $final): int
    {
        $length = strlen($bytes);
        [$cutAt, $searched, $this->cutSearched] = [$at, $this->cutSearched, 0];
        while ($at < $length) {
            $char = $bytes[$at];
            // Where the search for the end of this token starts.
            $from = $at === $cutAt ? $at + $searched : $at;

            if (str_contains(self::WHITESPACE, $char)) {
                if ($this->spaceTo !== $this->base + $at) {
                    $this->spaceFrom = $this->base + $at;
                }
                $at += strspn($bytes, self::WHITESPACE, $at);
                $this->spaceTo = $this->base + $at;

                continue;
            }

            if ($char === '%') {
                $end = $from + strcspn($bytes, "\r\n", $from);
                if ($end >= $length && ! $final) {
                    return $this->cut($at, $end);
                }
                $this->spend();
                if ($this->recordStructure) {
                    PdfHiddenStructure::text(substr($bytes, $at + 1, $end - $at - 1), comment: true);
                }
                $at = $end;

                continue;
            }

            $this->tokenAt = $this->base + $at;

            if ($char === '(') {
                $end = $this->stringEnd($bytes, $at, $from);
                if ($end === null) {
                    return $final ? throw $this->broken('a text string is never closed') : $at;
                }
                if ($this->recordStructure) {
                    PdfHiddenStructure::text(substr($bytes, $at + 1, $end - $at - 2), comment: false);
                }
                $afterLinkName = $this->afterLinkName;
                if ($this->value('(string)') !== null || $afterLinkName) {
                    self::checkLink(self::literal(self::linkText($bytes, $at + 1, $end - $at - 2)));
                }
                $at = $end;

                continue;
            }

            if ($char === '<' || $char === '>') {
                if ($at + 1 >= $length && ! $final) {
                    return $at;
                }
                if (($bytes[$at + 1] ?? '') === $char) {
                    $char === '<' ? $this->open($this->base + $at) : $this->close();
                    $at += 2;

                    continue;
                }
                if ($char === '<') {
                    $end = strpos($bytes, '>', $from);
                    if ($end === false) {
                        return $final ? throw $this->broken('a hex string is never closed') : $this->cut($at, $length);
                    }
                    if ($this->recordStructure) {
                        PdfHiddenStructure::text(substr($bytes, $at, $end - $at), comment: false);
                    }
                    $afterLinkName = $this->afterLinkName;
                    if ($this->value('<hex>') !== null || $afterLinkName) {
                        self::checkLink(self::hex(self::linkText($bytes, $at + 1, $end - $at - 1)));
                    }
                    $at = $end + 1;

                    continue;
                }
                // A lone ">" is no PDF syntax.
                $this->stray('>');
                $at++;

                continue;
            }

            if ($char === '/') {
                $from = max($from, $at + 1);
                $end = $from + strcspn($bytes, self::ENDS_TOKEN, $from);
                if ($end >= $length && ! $final) {
                    return $this->cut($at, $end);
                }
                $name = $this->name(substr($bytes, $at + 1, min($end - $at - 1, self::MAX_NAME_BYTES)));
                $this->value('/'.$name);
                // Whatever the dictionary tracking makes of it, a string right after /URI or /Base is checked.
                $this->afterLinkName = ! $this->encryptionOnly && in_array($name, self::LINK_KEYS, true);
                $at = $end;

                continue;
            }

            if ($char === '[' || $char === ']') {
                $this->value($char);
                $char === '[' ? $this->nest(1) : $this->nest(-1);
                $at++;

                continue;
            }

            if (str_contains('{})', $char)) {
                // Braces belong to PostScript calculator functions and page content; a lone ")" to nothing.
                $this->stray($char);
                $at++;

                continue;
            }

            $end = $from + strcspn($bytes, self::ENDS_TOKEN, $from);
            if ($end >= $length && ! $final) {
                return $this->cut($at, $end);
            }
            $size = $end - $at;
            if ($size > self::MAX_WORD_BYTES) {
                throw $this->broken('a word longer than 1 MB');
            }
            $word = substr($bytes, $at, $size);

            if ($word === 'stream') {
                // The keyword ends with CRLF or LF (a lone CR is tolerated); a CR at the end may still have its LF coming.
                // Readers pass over spaces before it. On anything else they differ (PDFium and pdf.js take the data from the
                // next line on), and would then read other bytes than this check: refused.
                $dataAt = $at + $size + strspn($bytes, ' ', $at + $size);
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
                    default => throw FileRefused::pdfUnreadable('a stream whose data does not start on a new line'),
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
                    || preg_match('/\sEI(?=[\0\t\n\f\r \/\[<(%]|$)/', $bytes, $operator, PREG_OFFSET_CAPTURE, $dataAt) !== 1) {
                    return $final ? throw $this->broken('an inline image never ends') : $at;
                }
                $this->value('ID');
                $at = $operator[0][1] + 3;

                continue;
            }

            $this->word($word, $this->base + $at);
            $at += $size;
        }

        return $at;
    }

    /**
     * A name as the file spec reads it, judged as the real readers read it too: PDFium ends it at a raw 0x80 or 0xFF,
     * poppler at an escaped NUL ("#00"). Refused when either reading is active. In object syntax a plain name with such
     * a tail is refused whatever it says: "/Kids" to one reader is another key to the next. A name in Bangla or Chinese
     * letters is not plain where it is cut, and passes.
     */
    private function name(string $raw): string
    {
        $name = self::decodeName($raw);
        $cut = self::cutName($raw);
        foreach ([$name, $cut] as $read) {
            if ($read === 'Encrypt') {
                // Encrypted strings and streams can not be read by this check.
                throw FileRefused::pdfEncrypted();
            }
            // An open action is judged when its dictionary closes; outside one, or spelled for one reader only, it is not.
            $opens = $this->pageFacts && $read === self::OPEN_ACTION && ($this->depth === 0 || $read !== $name);
            if ($opens || (! $this->encryptionOnly && in_array($read, self::ACTIVE_NAMES, true))) {
                throw FileRefused::activeContent();
            }
        }
        if ($this->strict && $cut !== $name && preg_match('/^[\x21-\x7E]+$/D', $cut) === 1) {
            throw FileRefused::pdfUnreadable('a name that readers end in different places');
        }

        return $name;
    }

    /** The name as the shortest reading of the real readers has it. */
    private static function cutName(string $raw): string
    {
        $name = self::decodeName(substr($raw, 0, strcspn($raw, self::ENDS_TOKEN_IN_PDFIUM)));

        return substr($name, 0, strcspn($name, "\0"));
    }

    /** The token at $at goes on in the next piece: its bytes up to $searchedTo need no second search for its end. */
    private function cut(int $at, int $searchedTo): int
    {
        $this->cutSearched = $searchedTo - $at;

        return $at;
    }

    /** A refusal that also notes from which token on the bytes are no page content (see $brokenAt). */
    private function broken(string $why): FileRefused
    {
        $this->brokenAt = $this->tokenAt;

        return FileRefused::pdfUnreadable($why);
    }

    /**
     * Bytes that are no page content cannot be read as tokens, so they are searched: an active name, plain or with "#xx"
     * escapes, is active content, an open action with them (nobody can say what it does there). A link or /Encrypt there
     * cannot be judged: it leaves the refusal the bytes already earned.
     *
     * @throws FileRefused
     */
    public static function searchBroken(string $bytes, int $from, FileRefused $refusal): void
    {
        static $pattern = null;
        $pattern ??= '~/('.implode('|', array_map(
            // Each byte as itself or as its "#xx" escape.
            fn (string $name): string => implode('', array_map(
                fn (string $byte): string => sprintf('(?:%s|#(?i:%s))', $byte, bin2hex($byte)), str_split($name),
            )),
            [...self::ACTIVE_NAMES, self::OPEN_ACTION, ...self::LINK_KEYS, 'Encrypt'],
        )).')(?=['.preg_quote(self::ENDS_TOKEN.self::ENDS_TOKEN_IN_PDFIUM, '~').']|#00|\z)~';

        $found = preg_match($pattern, $bytes, $match, 0, $from);
        if ($found === 0) {
            return;
        }
        $name = self::decodeName($match[1] ?? '');

        throw $found === 1 && ($name === self::OPEN_ACTION || in_array($name, self::ACTIVE_NAMES, true))
            ? FileRefused::activeContent() : $refusal;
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
        $topLevel = $this->depth === 0 && $this->arrayDepth === 0;

        if ($this->pageFacts && $this->recordStructure && $word !== 'obj'
            && preg_match('/(?<![A-Za-z_])obj(?![A-Za-z_])/', $word) === 1) {
            // "0obj", or "obj" and a byte that is white space to some readers only: an object header to those.
            throw FileRefused::pdfUnreadable('an "obj" glued to other bytes');
        }
        if ($this->strict && strpbrk($word, self::ENDS_TOKEN_IN_PDFIUM) !== false) {
            throw FileRefused::pdfUnreadable('a word that readers end in different places');
        }
        if ($this->strict && $this->frames !== [] && in_array($word, self::STRUCTURE_WORDS, true)) {
            throw FileRefused::pdfUnreadable("\"{$word}\" inside a dictionary or array that is never closed");
        }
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
                $this->startxrefAt[] = $offset;
            } elseif ($word === 'trailer') {
                [$this->awaitTrailer, $this->trailerSection] = [true, null];
            } elseif ($word === 'obj') {
                $this->objectHeader();
                if ($this->pageFacts && $this->lastHeader === null) {
                    // "2.0 0 obj" and "+2 0 obj" are headers to a reader that rebuilds the file.
                    throw FileRefused::pdfUnreadable('an "obj" with no plain object number before it');
                }
            } elseif ($word === 'endobj') {
                // "obj 42 endobj" with nothing else between: the object is one direct whole number.
                if ($this->lastHeader !== null && count($this->recent) === 2 && $this->recent[0][0] === 'obj'
                    && ctype_digit($this->recent[1][0])) {
                    $this->objectIntegers[$this->lastHeader[2]] = (int) $this->recent[1][0];
                }
                if ($this->lastHeader !== null && $this->kind === 'D') {
                    $this->openings .= pack('J', $this->lastHeader[2]);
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

    /**
     * One number per object: its own number in the low 32 bits, the generation above them. Never the other way round: PHP
     * finds a whole-number key by its low bits, and nearly every generation is 0.
     */
    public static function objectKey(int $number, int $generation): int
    {
        return $generation << 32 | $number;
    }

    public static function keyNumber(int $key): int
    {
        return $key & 0xFFFFFFFF;
    }

    public static function keyGeneration(int $key): int
    {
        return $key >> 32;
    }

    /** Can an object have this number and generation (both only digits)? See MAX_OBJECT_NUMBER. */
    public static function isObject(string $number, string $generation = '0'): bool
    {
        return (int) $number <= self::MAX_OBJECT_NUMBER && (int) $generation <= self::MAX_GENERATION;
    }

    /** One packed xref entry (see ENTRY_BYTES); values that can not be real offsets or numbers are refused. */
    public static function xrefEntry(int $kind, int $number, int $field, int $generation, int $section): string
    {
        if ($number > self::MAX_OBJECT_NUMBER || $field > 0xFFFFFFFF || $generation > self::MAX_GENERATION) {
            throw FileRefused::pdfUnreadable('an xref entry with values out of range');
        }

        return pack('CNNnN', $kind, $number, $field, $generation, $section);
    }

    private function objectHeader(): void
    {
        // An "obj" that is no header ends whatever object came before.
        $this->lastHeader = null;
        if (count($this->recent) === 2 && ctype_digit($this->recent[0][0]) && ctype_digit($this->recent[1][0])
            && strlen($this->recent[0][0]) <= 10 && strlen($this->recent[1][0]) <= 5) {
            [[$number, $offset], [$generation]] = $this->recent;
            if (! self::isObject($number, $generation)) {
                throw FileRefused::pdfUnreadable('an object number no reader has to take');
            }
            if (count($this->objectHeaders) >= self::MAX_OBJECTS) {
                throw FileRefused::pdfUnreadable('more than '.self::MAX_OBJECTS.' objects');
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

    /** A ">", "{", "}" or ")" outside any string: refused in object syntax, a plain token in page content. */
    private function stray(string $char): void
    {
        if ($this->strict) {
            throw FileRefused::pdfUnreadable("a stray \"{$char}\" in object syntax");
        }
        $this->value($char);
    }

    /**
     * The top-level entries of a dictionary: key (without "/") => its value tokens. A key given twice is refused:
     * readers differ on which one wins.
     *
     * @param  list<string>  $tokens
     * @return array<string, list<string>>
     */
    public static function entries(array $tokens): array
    {
        $entries = [];
        $count = count($tokens);
        $at = 0;
        while ($at < $count) {
            $key = $tokens[$at];
            if (! str_starts_with($key, '/')) {
                throw FileRefused::pdfUnreadable('a dictionary that is not key and value pairs');
            }
            $key = substr($key, 1);
            if (isset($entries[$key])) {
                throw FileRefused::pdfUnreadable("a dictionary names /{$key} twice");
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
            throw FileRefused::pdfUnreadable('a dictionary key without a value');
        }

        if ($first === '[' || $first === '<<') {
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
            throw FileRefused::pdfUnreadable('a dictionary value is never closed');
        }

        // An indirect reference "12 0 R" is one value of three tokens.
        if (ctype_digit($first) && ctype_digit($tokens[$at + 1] ?? '') && ($tokens[$at + 2] ?? null) === 'R') {
            return 3;
        }

        return 1;
    }

    private function spend(): void
    {
        if (++$this->tokenCount > $this->tokenLimit) {
            throw FileRefused::pdfUnreadable('too many tokens');
        }
        if ($this->tokenCount % 1024 === 0 && memory_get_usage() > $this->memoryLimit) {
            throw FileRefused::pdfUnreadable('it takes too much memory to check');
        }
    }

    private function nest(int $step): void
    {
        if ($step < 0) {
            $isArray = $this->frames !== [] && ! $this->frames[count($this->frames) - 1][0];
            if ($this->strict && ! $isArray) {
                throw FileRefused::pdfUnreadable('a "]" that closes no array');
            }
            $this->arrayDepth = max(0, $this->arrayDepth - 1);
            if ($isArray) {
                array_pop($this->frames);
            }
        } else {
            $this->arrayDepth++;
            $this->item('array', '[');
            $this->frames[] = [false, false, null];
        }
        if ($this->depth + $this->arrayDepth > self::MAX_DEPTH) {
            throw $this->broken('nesting deeper than '.self::MAX_DEPTH.' levels');
        }
        if ($this->depth === 0 && $this->arrayDepth === 0) {
            $this->containerTokens = 0;
        }
    }

    private function open(int $offset): void
    {
        $this->spend();
        $this->afterLinkName = false;
        if ($this->tableAt !== null) {
            throw FileRefused::pdfUnreadable('a broken xref table');
        }
        if ($this->depth === 0) {
            $this->tokens = [];
            if ($this->arrayDepth === 0) {
                if ($this->objectStream && ++$this->streamObjects > $this->objectLimit) {
                    throw FileRefused::pdfUnreadable('object streams with more than '.self::MAX_STREAM_OBJECTS.' objects');
                }
                $this->topLevel('<<', $offset);
                // The object this dictionary is the value of: the header just read in the file, or (in an object
                // stream's content) its own offset, which the header of the object stream names.
                $last = $this->recent[count($this->recent) - 1][0] ?? null;
                $this->dictionaryOf = match (true) {
                    ! $this->recordStructure => $offset,
                    $last === 'obj' && $this->lastHeader !== null => $this->lastHeader[2],
                    default => null,
                };
                // "N G << >> obj" is no object header.
                $this->recent = [];
            } else {
                $this->dictionaryOf = null;
                $this->lastKind('o');
            }
        } else {
            $this->containerToken('<<');
        }
        $this->item('dict', '<<');
        $this->frames[] = [true, true, null];
        $this->depth++;
        $this->closed = null;
        if ($this->depth + $this->arrayDepth > self::MAX_DEPTH) {
            throw $this->broken('nesting deeper than '.self::MAX_DEPTH.' levels');
        }
    }

    private function close(): void
    {
        $this->spend();
        $this->afterLinkName = false;
        $isDictionary = $this->frames !== [] && $this->frames[count($this->frames) - 1][0];
        if ($this->strict && ! $isDictionary) {
            throw FileRefused::pdfUnreadable('a ">>" that closes no dictionary');
        }
        if ($this->depth === 0) {
            $this->closed = null;

            return;
        }
        $this->depth--;
        if ($isDictionary) {
            array_pop($this->frames);
        }
        if ($this->depth === 0) {
            $this->closed = $this->tokens;
            if ($this->pageFacts && $this->arrayDepth === 0 && in_array('/GoTo', $this->tokens, true) && self::opens(['<<', ...$this->tokens, '>>'])) {
                $this->lastKind('D');
            }
            if ($this->pageFacts && in_array('/'.self::OPEN_ACTION, $this->tokens, true)) {
                $this->openAction();
            }
            if ($this->recordStructure && in_array('/Linearized', $this->tokens, true)) {
                $this->linearized = true;
            }
            if ($this->dictionaryOf !== null && $this->arrayDepth === 0 && in_array('/Catalog', $this->tokens, true)) {
                $entries = self::entries($this->tokens);
                if (($entries['Type'] ?? null) === ['/Catalog']) {
                    // Only the /Pages value is kept: a few tokens, never the whole dictionary.
                    $this->catalogs[$this->dictionaryOf] = array_slice($entries['Pages'] ?? [], 0, 4);
                }
            }
            if ($this->pageFacts && $this->dictionaryOf !== null && $this->arrayDepth === 0) {
                $this->facts[$this->dictionaryOf] = PdfPageCount::fact($this->tokens);
            }
            if ($this->pageFacts && $this->recordStructure && $this->arrayDepth === 0 && in_array('/Root', $this->tokens, true)) {
                $root = self::entries($this->tokens)['Root'] ?? null;
                // Two are as bad as many; the check looks once everything is read.
                if ($root !== null && count($this->roots) < 2) {
                    $this->roots[implode(' ', $root)] = true;
                }
            }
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

    private function topLevel(string $token, int $offset): void
    {
        if (! $this->objectStream) {
            if ($token === 'obj') {
                $this->kind = '';

                return;
            }
            if ($this->lastHeader === null || ! $this->pageFacts || ! $this->recordStructure) {
                return;
            }
        }
        $kind = match (true) {
            ctype_digit($token) => 'd',
            $token === 'R' => 'R',
            // One token is a place by itself; an array is one until a dictionary in it says otherwise.
            $token === '[' || self::isPlace($token) => 'D',
            default => 'o',
        };
        if ($this->objectStream) {
            $this->topLevel .= pack('Na', $offset, $kind);
        } else {
            // A second value in one object, which no reader reads alike, is none.
            $this->kind = $this->kind === '' ? $kind : 'x';
        }
    }

    /** The top-level value being read turns out to be this kind: an array that holds a dictionary, a "go to" action. */
    private function lastKind(string $kind): void
    {
        if ($this->objectStream) {
            $this->topLevel[strlen($this->topLevel) - 1] = $kind;
        } elseif ($this->kind !== 'x') {
            $this->kind = $kind;
        }
    }

    /**
     * What a file may do when it is opened: go to a place in itself. The place is an array, a name or a text; or the value
     * is an action /S /GoTo with such a place as its /D, and no /Next that starts another action.
     *
     * @param  list<string>  $value
     */
    private static function opens(array $value): bool
    {
        if ($value[0] !== '<<') {
            return $value[0] === '[' ? ! in_array('<<', $value, true)
                : count($value) === 1 && self::isPlace($value[0]);
        }
        try {
            $action = self::entries(array_slice($value, 1, -1));
        } catch (FileRefused) {
            return false;
        }

        return ($action['S'] ?? null) === ['/GoTo'] && ! isset($action['Next'])
            && isset($action['D']) && $action['D'][0] !== '<<' && self::opens($action['D']);
    }

    /** A named place: a name or a text. */
    private static function isPlace(string $token): bool
    {
        return $token[0] === '/' || $token === '(string)' || $token === '<hex>';
    }

    /** The dictionary that just closed names an open action: allowed, kept until the object it names is known, or refused. */
    private function openAction(): void
    {
        $names = count(array_keys($this->tokens, '/'.self::OPEN_ACTION, true));
        try {
            $value = $names === 1 && $this->dictionaryOf !== null ? self::entries($this->tokens)[self::OPEN_ACTION] ?? null : null;
        } catch (FileRefused) {
            $value = null;
        }
        if ($value !== null && self::opens($value)) {
            return;
        }
        if ($value === null || count($value) !== 3 || $value[2] !== 'R') {
            throw FileRefused::activeContent();
        }
        // One past the cap is enough for the refusal, which comes once everything is read.
        if (count($this->openActions) <= self::MAX_OPEN_ACTIONS) {
            $this->openActions["{$value[0]} {$value[1]}"] = [(int) $value[0], (int) $value[1]];
        }
    }

    /** @return string|null the link key (URI, Base) when this token is a link text to check */
    private function value(string $token, bool $word = false): ?string
    {
        $this->spend();
        $this->afterLinkName = false;
        if ($this->depth === 0 && $this->arrayDepth === 0) {
            $this->topLevel($token, $this->tokenAt);
        }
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

        return match (true) {
            $token === '[' || $token === ']' => null,
            $token === '(string)' || $token === '<hex>' => $this->item('string', $token),
            $token[0] === '/' && ! $word => $this->item('name', $token),
            default => $this->item('other', $token),
        };
    }

    private function containerToken(string $token): void
    {
        if (++$this->containerTokens > self::MAX_CONTAINER_TOKENS) {
            throw $this->broken('a dictionary or array with more than '.self::MAX_CONTAINER_TOKENS.' items');
        }
        if ($this->depth > 0) {
            $this->tokens[] = $token;
        }
    }

    /**
     * A value or key inside the innermost dictionary. Returns the link key when the value is a text string under
     * /URI or /Base; any other value there (a reference, number, name, array, null) can not be checked and is
     * refused, except the catalog's URI dictionary (a dictionary under /URI), whose /Base is checked in turn.
     */
    private function item(string $kind, string $token): ?string
    {
        $top = count($this->frames) - 1;
        if ($top < 0 || ! $this->frames[$top][0]) {
            return null;
        }
        [, $expectsKey, $key] = $this->frames[$top];
        if ($expectsKey) {
            // Only a name is a key; the "0 R" after a reference's number lands here and is skipped.
            if ($kind === 'name') {
                $this->frames[$top] = [true, false, substr($token, 1)];
            }

            return null;
        }
        $this->frames[$top] = [true, true, null];
        // The encryption pass leaves links to the full pass: encrypted link text is not readable text.
        if ($this->encryptionOnly || ! in_array($key, self::LINK_KEYS, true)) {
            return null;
        }

        return match (true) {
            $kind === 'string' => $key,
            $kind === 'dict' && $key === 'URI' => null,
            default => throw FileRefused::pdfUnreadable('a link address that is not a text string'),
        };
    }

    /** The raw content of a link string, refused when too long to check. */
    private static function linkText(string $bytes, int $from, int $length): string
    {
        if ($length > 2 * self::MAX_LINK_BYTES) {
            throw FileRefused::pdfUnreadable('a link text over 64 KB');
        }

        return substr($bytes, $from, $length);
    }

    /**
     * Only web, mail and phone links pass. The text is decoded first (UTF-16BE, UTF-16LE, UTF-8 byte order marks),
     * then leading whitespace and control bytes are skipped and tabs and line ends dropped, as URL parsers do.
     */
    private static function checkLink(string $text): void
    {
        if (strlen($text) > self::MAX_LINK_BYTES) {
            throw FileRefused::pdfUnreadable('a link text over 64 KB');
        }
        $text = match (true) {
            str_starts_with($text, "\xFE\xFF") => (string) mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE'),
            str_starts_with($text, "\xFF\xFE") => (string) mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($text, "\xEF\xBB\xBF") => substr($text, 3),
            default => $text,
        };
        $text = strtolower(str_replace(["\t", "\n", "\r"], '', ltrim($text, implode('', array_map(chr(...), range(0, 32))))));
        foreach (self::ALLOWED_LINK_SCHEMES as $scheme) {
            if (str_starts_with($text, $scheme)) {
                return;
            }
        }

        throw FileRefused::activeContent();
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

    /**
     * Offset just after the ")" that closes the string opened at $at; strings nest and "\" escapes one byte. $from is
     * where the last piece stopped searching. Null when the end is not in $bytes: how far this search came is noted.
     */
    private function stringEnd(string $bytes, int $at, int $from): ?int
    {
        $length = strlen($bytes);
        $depth = $from > $at ? $this->cutDepth : 0;
        $next = $from;
        while (true) {
            $next += strcspn($bytes, '\\()', $next);
            // A "\" waits for the byte it escapes.
            if ($next >= $length || ($bytes[$next] === '\\' && $next + 1 >= $length)) {
                break;
            }
            match ($bytes[$next]) {
                '\\' => $next++,
                '(' => $depth++,
                default => $depth--,
            };
            $next++;
            if ($depth === 0) {
                return $next;
            }
        }
        $this->cutDepth = $depth;
        $this->cut($at, $next);

        return null;
    }
}
