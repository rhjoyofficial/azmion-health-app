<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Finds a file's real type from its first bytes (spec/03 section 8.5 step 3: by signature, never by the name or
 * the type the client sent). Knows only the fixed safe list the uploads.allowed_types setting chooses from;
 * anything else is "unknown" and refused.
 *
 * PDF readers accept "%PDF-" anywhere in the first 1024 bytes. So such a file is a PDF here too (and gets the PDF
 * checks), and a file that looks like another type but carries that marker is a polyglot and is refused.
 */
final class ContentType
{
    /** Bytes sniff() needs to see. */
    public const int HEAD_BYTES = 1024;

    private const string PDF_MARKER = '%PDF-';

    private const array HEIC_BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx'];

    private const array M4A_BRANDS = ['M4A ', 'M4B ', 'mp42', 'mp41', 'isom', 'iso2'];

    public static function sniff(string $head): ?string
    {
        $head = substr($head, 0, self::HEAD_BYTES);
        $other = self::signature($head);
        $pdf = str_contains($head, self::PDF_MARKER);

        return match (true) {
            $other !== null && $pdf => null,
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
