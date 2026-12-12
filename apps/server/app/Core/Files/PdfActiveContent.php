<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Refuses PDFs that carry active content (spec/03 section 8.5 step 3: JavaScript, embedded files; launch actions too).
 * Reads the PDF's names as written, including "#xx" escapes (/J#61vaScript). Names inside compressed object
 * streams are not seen: the antivirus scan of step 4 is the second line for those.
 */
final class PdfActiveContent
{
    private const array ACTIVE_NAMES = ['JavaScript', 'JS', 'EmbeddedFile', 'EmbeddedFiles', 'Launch'];

    private const int CHUNK = 65536;

    // A name split across two reads is still seen: each read keeps this many bytes of the one before.
    private const int OVERLAP = 256;

    /** @param resource $stream read from its current position to the end; the caller rewinds */
    public static function found($stream): bool
    {
        $tail = '';
        while (! feof($stream)) {
            $read = fread($stream, self::CHUNK);
            if ($read === false || $read === '') {
                break;
            }
            $window = $tail.$read;
            if (self::hasActiveName($window)) {
                return true;
            }
            $tail = substr($window, -self::OVERLAP);
        }

        return false;
    }

    private static function hasActiveName(string $bytes): bool
    {
        preg_match_all('~/([A-Za-z0-9#]+)~', $bytes, $matches);
        foreach ($matches[1] as $name) {
            $plain = preg_replace_callback('/#([0-9A-Fa-f]{2})/', fn (array $hex): string => chr((int) hexdec($hex[1]) & 0xFF), $name);
            if (in_array($plain, self::ACTIVE_NAMES, true)) {
                return true;
            }
        }

        return false;
    }
}
