<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Does it begin like a film we take (plan-WP-23 decision 2)? MP4 and MOV begin with the box `ftyp`, which names the kind of the file
 * (the major brand) and other kinds it can be read as. ContentType answers `audio/mp4` for some of these bytes, and the vault
 * depends on that, so films are asked here.
 *
 * It keeps wrong files out early and proves nothing: whatever passes is still hostile until the film cutter has read it.
 */
enum FilmType
{
    case Film;

    /** A 3GP film of an old phone: it usually holds pictures the cutter does not open, so it is refused with words of its own. */
    case OldPhone;

    private const array FILMS = ['isom', 'iso2', 'iso3', 'iso4', 'iso5', 'iso6', 'iso7', 'iso8', 'iso9', 'mp41', 'mp42', 'avc1', 'qt  ', 'M4V ', 'M4VH', 'M4VP', 'MSNV'];

    /** Sound and pictures in the same kind of file. They may name a film brand beside their own, so they are asked first. */
    private const array NO_FILMS = ['M4A ', 'M4B ', 'M4P ', 'F4A ', 'F4B ', 'heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1', 'miaf', 'avif', 'avis'];

    private const int MIN_BOX = 16;

    /** A real one has 20 to 60 bytes. */
    private const int MAX_BOX = 512;

    /** @param  string  $head  the first bytes of the file, at least MAX_BOX of them when it has as many */
    public static function sniff(string $head): ?self
    {
        if (strlen($head) < self::MIN_BOX || substr($head, 4, 4) !== 'ftyp') {
            return null;
        }
        $size = unpack('N', $head)[1] ?? 0;
        if ($size < self::MIN_BOX || $size > min(self::MAX_BOX, strlen($head)) || $size % 4 !== 0) {
            return null;
        }

        $major = substr($head, 8, 4);
        $also = $size > self::MIN_BOX ? str_split(substr($head, self::MIN_BOX, $size - self::MIN_BOX), 4) : [];

        return match (true) {
            str_starts_with($major, '3g') => self::OldPhone,
            in_array($major, self::NO_FILMS, true) => null,
            array_intersect([$major, ...$also], self::FILMS) !== [] => self::Film,
            default => null,
        };
    }
}
