<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Finds a file's real type from its first bytes (spec/03 section 8.5 step 3: by signature, never by the name or
 * the type the client sent). Knows only the fixed safe list the uploads.allowed_types setting chooses from;
 * anything else is "unknown" and refused.
 *
 * A PDF is a file whose "%PDF-" marker starts in the first 1024 bytes with only whitespace (after an optional UTF-8
 * BOM) before it. Readers accept other bytes before the marker too, which is how a file is one type to one program
 * and a PDF to another: a marker with anything else before it, or inside another type, is refused.
 */
final class ContentType
{
    /** Bytes sniff() needs to see. */
    public const int HEAD_BYTES = 1024;

    private const string PDF_MARKER = '%PDF-';

    private const string UTF8_BOM = "\xEF\xBB\xBF";

    // PDF whitespace without NUL: a NUL before the marker means binary, the start of some other format.
    private const string WHITESPACE = "\t\n\f\r ";

    private const array HEIC_BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx'];

    private const array M4A_BRANDS = ['M4A ', 'M4B ', 'mp42', 'mp41', 'isom', 'iso2'];

    public static function sniff(string $head): ?string
    {
        $head = substr($head, 0, self::HEAD_BYTES);
        $other = self::signature($head);
        $marker = strpos($head, self::PDF_MARKER);
        $before = $marker === false ? '' : substr($head, 0, $marker);
        if (str_starts_with($before, self::UTF8_BOM)) {
            $before = substr($before, strlen(self::UTF8_BOM));
        }
        $pdf = $marker !== false && strspn($before, self::WHITESPACE) === strlen($before);

        return match (true) {
            $marker !== false && ($other !== null || ! $pdf) => null,
            $pdf => 'application/pdf',
            default => $other,
        };
    }

    private static function signature(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($head, 'OggS') => 'audio/ogg',
            substr($head, 4, 4) === 'ftyp' => self::isoMedia($head),
            // ADTS frame: 12 sync bits, then MPEG version, layer 00 (AAC). A JPEG (FF D8) never matches.
            strlen($head) >= 2 && $head[0] === "\xFF" && (ord($head[1]) & 0xF6) === 0xF0 => 'audio/aac',
            default => null,
        };
    }

    /** HEIC photos and M4A audio share the ISO media box; the brands in the ftyp box tell them apart. */
    private static function isoMedia(string $head): ?string
    {
        $boxSize = unpack('N', substr($head, 0, 4));
        $end = min(is_array($boxSize) && is_int($boxSize[1]) ? $boxSize[1] : 0, strlen($head));
        if ($end < 12) {
            return null;
        }

        $brands = [substr($head, 8, 4)];
        for ($at = 16; $at + 4 <= $end; $at += 4) {
            $brands[] = substr($head, $at, 4);
        }

        return match (true) {
            array_intersect($brands, self::HEIC_BRANDS) !== [] => 'image/heic',
            in_array($brands[0], self::M4A_BRANDS, true) => 'audio/mp4',
            default => null,
        };
    }
}
