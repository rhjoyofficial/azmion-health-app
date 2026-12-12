<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Reads PDF syntax the way a PDF reader does: comments and text strings are skipped as wholes, so a "/JS" or a
 * "1 0 obj" written inside a string or a comment can neither raise nor hide anything. Every name is checked
 * against the active-content list as it is read. Remembers the top-level dictionary that ends right before a
 * "stream" keyword, so the caller can decide how to read that stream.
 *
 * Fed in pieces: read() stops before a token that may continue in the next piece (unless $final).
 */
final class PdfTokens
{
    /** Names that make a PDF do something on its own (spec/03 section 8.5 step 3, security review 12 Dec). */
    public const array ACTIVE_NAMES = ['JavaScript', 'JS', 'EmbeddedFile', 'EmbeddedFiles', 'Launch', 'AA', 'XFA',
        'RichMedia', 'SubmitForm', 'ImportData', 'GoToE', 'GoToR'];

    private const string WHITESPACE = "\0\t\n\f\r ";

    private const string ENDS_TOKEN = "\0\t\n\f\r ()<>[]{}/%";

    /**
     * The dictionary of the stream just found, as tokens; the caller takes it and sets it back to null.
     *
     * @var list<string>|null
     */
    public ?array $streamDictionary = null;

    private int $depth = 0;

    /** @var list<string> */
    private array $tokens = [];

    /** @var list<string>|null the top-level dictionary that just closed, while nothing but space follows it */
    private ?array $closed = null;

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
                $at += strspn($bytes, self::WHITESPACE, $at);

                continue;
            }

            if ($char === '%') {
                $end = $at + strcspn($bytes, "\r\n", $at);
                if ($end >= $length && ! $final) {
                    return $at;
                }
                $at = $end;

                continue;
            }

            if ($char === '(') {
                $end = self::stringEnd($bytes, $at);
                if ($end === null) {
                    return $final ? throw FileRefused::pdfUnreadable('a text string is never closed') : $at;
                }
                $this->value('(string)');
                $at = $end;

                continue;
            }

            if ($char === '<' || $char === '>') {
                if ($at + 1 >= $length && ! $final) {
                    return $at;
                }
                $double = ($bytes[$at + 1] ?? '') === $char;
                if ($double) {
                    $char === '<' ? $this->open() : $this->close();
                    $at += 2;

                    continue;
                }
                if ($char === '<') {
                    $end = strpos($bytes, '>', $at);
                    if ($end === false) {
                        return $final ? throw FileRefused::pdfUnreadable('a hex string is never closed') : $at;
                    }
                    $this->value('<hex>');
                    $at = $end + 1;

                    continue;
                }
                $at++;

                continue;
            }

            if ($char === '/') {
                $size = strcspn($bytes, self::ENDS_TOKEN, $at + 1);
                if ($at + 1 + $size >= $length && ! $final) {
                    return $at;
                }
                $name = self::decodeName(substr($bytes, $at + 1, $size));
                if (in_array($name, self::ACTIVE_NAMES, true)) {
                    throw FileRefused::activeContent();
                }
                $this->value('/'.$name);
                $at += 1 + $size;

                continue;
            }

            if (str_contains('[]{})', $char)) {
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
                if ($this->depth !== 0 || $this->closed === null) {
                    throw FileRefused::pdfUnreadable('a stream without its dictionary');
                }
                $dataAt += match (true) {
                    substr($bytes, $dataAt, 2) === "\r\n" => 2,
                    in_array($bytes[$dataAt] ?? '', ["\n", "\r"], true) => 1,
                    default => 0,
                };
                $this->streamDictionary = $this->closed;
                $this->closed = null;

                return $dataAt;
            }

            $this->value($word);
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

    private function open(): void
    {
        if ($this->depth === 0) {
            $this->tokens = [];
        } else {
            $this->tokens[] = '<<';
        }
        $this->depth++;
        $this->closed = null;
    }

    private function close(): void
    {
        if ($this->depth === 0) {
            $this->closed = null;

            return;
        }
        $this->depth--;
        if ($this->depth === 0) {
            $this->closed = $this->tokens;
        } else {
            $this->tokens[] = '>>';
        }
    }

    private function value(string $token): void
    {
        if ($this->depth > 0) {
            $this->tokens[] = $token;
        } else {
            $this->closed = null;
        }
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
