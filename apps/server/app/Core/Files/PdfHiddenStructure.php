<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Looks for PDF structure in bytes the check does not read as syntax: raw stream data (images, fonts, colour
 * profiles, metadata, functions, and the compressed bytes of every filtered stream), text strings and comments.
 * A reader repairing a damaged file scans raw bytes for "N G obj" headers, "trailer" and "xref" (pdf.js line by line,
 * MuPDF with its lexer), and a reader fed a bad xref entry parses an object at any offset; both would see objects
 * this check never read. Any such pattern is refused (pdf_unreadable).
 *
 * The header search is at least as permissive as those readers: two numbers (signs and decimal points allowed, as
 * pdf.js's lexer takes "+7" and "7.0") separated by any whitespace (pdf.js's \s and NUL, PDFium's 0x80 and 0xFF) or comments, then "obj"
 * not followed by a letter. It runs twice, once reading "%" as a comment between the numbers (a lexer) and once as
 * a plain byte (a reader starting inside the comment). A state machine, so a header split across reads is found
 * however long its whitespace runs.
 *
 * Keywords: in stream data, "trailer", "xref" and "startxref" between delimiters (MuPDF's lexer); in strings and
 * comments, "trailer" and "xref" where pdf.js's line scan starts a token (after a line end, "<", or "endobj" and
 * one byte), as plain words in text are common there. The last "startxref" of the file is checked apart, by
 * PdfActiveContent: readers search the raw bytes backwards for it.
 */
final class PdfHiddenStructure
{
    private const string DIGITS = '0123456789';

    /** Between two numbers: signs and points (part of a number to pdf.js) and whitespace. */
    private const string BETWEEN = ".+-\0\t\n\x0B\f\r \xA0\x80\xFF";

    private const string NUMBERS_AND_BETWEEN = '0123456789'.self::BETWEEN;

    private const int IDLE = 0;

    private const int FIRST = 1;

    private const int AFTER_FIRST = 2;

    private const int COMMENT_FIRST = 3;

    private const int SECOND = 4;

    private const int COMMENT_SECOND = 5;

    private const int O = 6;

    private const int OB = 7;

    private const int OBJ = 8;

    /** Regex class body: whitespace (with pdf.js's \v and no-break space, PDFium's 0x80 and 0xFF) and PDF delimiters. */
    private const string DELIMITED = '\x00\t\n\x0B\f\r \xA0\x80\xFF()<>\[\]{}\/%';

    private const string STREAM_KEYWORD = '/(?<![^'.self::DELIMITED.'])(?:startxref|trailer|xref)(?=['.self::DELIMITED.'])/';

    /** pdf.js starts a token after a line end, after "<", and after "endobj" and one more byte; then skips space. */
    private const string TEXT_KEYWORD = '/(?:[\r\n<]|endobj[\x08\t\n\x0B\f\r \xA0])[\t\n\r ]*+(?:trailer|xref)(?=[\t\n\x0B\f\r \xA0<])/';

    private const string COMMENT_KEYWORD = '/(?:[\r\n<]|endobj[\x08\t\n\x0B\f\r \xA0])[\t\n\r ]*+(?:trailer|xref)(?=[\t\n\x0B\f\r \xA0<]|\z)/';

    /** Longest keyword (startxref) plus the byte before it: kept from one piece of stream data for the next. */
    private const int CARRY = 10;

    /** @var array{int, int} header search state: [% as a comment, % as a byte] */
    private array $states = [self::IDLE, self::IDLE];

    private string $carry = '';

    /** Whether $carry starts at the first byte of the stream data (a delimiter is taken to come before it). */
    private bool $carryAtStart = true;

    /** One more piece of a stream's raw data. */
    public function stream(string $data): void
    {
        if ($data === '') {
            return;
        }
        $this->states = [
            self::headers($data, $this->states[0], comments: true, where: 'stream data'),
            self::headers($data, $this->states[1], comments: false, where: 'stream data'),
        ];

        $subject = $this->carry.$data;
        if (preg_match_all(self::STREAM_KEYWORD, $subject, $found, PREG_OFFSET_CAPTURE) === false) {
            throw FileRefused::pdfUnreadable('stream data it can not search');
        }
        foreach ($found[0] as [, $at]) {
            // At the start of a carry, the byte before is unknown here, and the match was judged with it before.
            if ($at > 0 || $this->carryAtStart) {
                throw FileRefused::pdfUnreadable('object syntax hidden inside stream data');
            }
        }
        $this->carryAtStart = $this->carryAtStart && strlen($subject) <= self::CARRY;
        $this->carry = substr($subject, -self::CARRY);
    }

    /** The stream data has ended; "endstream" follows, so a pending "obj" is glued to a letter: no header. */
    public function endStream(): void
    {
        [$this->states, $this->carry, $this->carryAtStart] = [[self::IDLE, self::IDLE], '', true];
    }

    /**
     * The content of a text string or a comment, whole. A hex string's content is given with its "<" first (a
     * token starts after it); a comment's without its "%" (its end of line follows it).
     */
    public static function text(string $content, bool $comment): void
    {
        $where = $comment ? 'a comment' : 'a text string';
        foreach ([true, false] as $comments) {
            if (self::headers($content, self::IDLE, $comments, $where) === self::OBJ) {
                // What follows is ")", ">" or an end of line: no letter, so "obj" ends here.
                throw FileRefused::pdfUnreadable("object syntax hidden inside {$where}");
            }
        }
        $found = preg_match($comment ? self::COMMENT_KEYWORD : self::TEXT_KEYWORD, $content);
        if ($found !== 0) {
            throw FileRefused::pdfUnreadable("object syntax hidden inside {$where}");
        }
    }

    /**
     * Runs the header search over $data from $state; returns the state at its end.
     *
     * @throws FileRefused a header
     */
    private static function headers(string $data, int $state, bool $comments, string $where): int
    {
        $length = strlen($data);
        $at = 0;
        while ($at < $length) {
            switch ($state) {
                case self::IDLE:
                    $at += strcspn($data, self::DIGITS, $at);
                    if ($at < $length) {
                        [$state, $at] = [self::FIRST, $at + 1];
                    }
                    break;
                case self::FIRST:
                case self::AFTER_FIRST:
                    $at += strspn($data, $state === self::FIRST ? self::DIGITS : self::BETWEEN, $at);
                    if ($at >= $length) {
                        break;
                    }
                    $char = $data[$at];
                    [$state, $at] = match (true) {
                        str_contains(self::BETWEEN, $char) => [self::AFTER_FIRST, $at + 1],
                        ctype_digit($char) => [self::SECOND, $at + 1],
                        $comments && $char === '%' => [self::COMMENT_FIRST, $at + 1],
                        default => [self::IDLE, $at],
                    };
                    break;
                case self::COMMENT_FIRST:
                case self::COMMENT_SECOND:
                    $at += strcspn($data, "\r\n", $at);
                    if ($at < $length) {
                        [$state, $at] = [$state === self::COMMENT_FIRST ? self::AFTER_FIRST : self::SECOND, $at + 1];
                    }
                    break;
                case self::SECOND:
                    // Two numbers seen: more numbers and space keep it so ("1 2 3 obj" holds "2 3 obj").
                    $at += strspn($data, self::NUMBERS_AND_BETWEEN, $at);
                    if ($at >= $length) {
                        break;
                    }
                    [$state, $at] = match (true) {
                        $data[$at] === 'o' => [self::O, $at + 1],
                        $comments && $data[$at] === '%' => [self::COMMENT_SECOND, $at + 1],
                        default => [self::IDLE, $at],
                    };
                    break;
                case self::O:
                case self::OB:
                    $next = $state === self::O ? 'b' : 'j';
                    [$state, $at] = $data[$at] === $next ? [$state + 1, $at + 1] : [self::IDLE, $at];
                    break;
                default:
                    if (! ctype_alpha($data[$at]) && $data[$at] !== '_') {
                        throw FileRefused::pdfUnreadable("object syntax hidden inside {$where}");
                    }
                    $state = self::IDLE;
            }
        }

        return $state;
    }
}
