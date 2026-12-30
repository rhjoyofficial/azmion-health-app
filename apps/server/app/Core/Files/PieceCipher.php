<?php

declare(strict_types=1);

namespace App\Core\Files;

use Generator;
use RuntimeException;

/**
 * Sealing a file that is played (plan-WP-16 decision 28): every MB is sealed for itself, so a player that jumps opens only the one
 * or two pieces it needs, where EnvelopeCipher must read from the start. XChaCha20-Poly1305 with a random nonce for each piece.
 *
 * Each piece is bound to the id of the file, to its own number and to how many there are, so none can be changed, moved, taken from
 * another file or left out. How many there are follows from the size in the row; a size that is not true opens nothing.
 *
 * Object layout: "BHP1" (format version) | pieces of (24 bytes nonce + up to 1 MB + 16 bytes seal). An empty file is one empty piece.
 */
final class PieceCipher
{
    private const string MAGIC = 'BHP1';

    private const int PIECE = 1048576;

    private const int NONCE = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    /** What a full piece takes in the object. */
    private const int SEALED = self::PIECE + self::NONCE + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

    public static function newKey(): string
    {
        return sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
    }

    /**
     * @param  resource  $plain  read to the end, which must come after exactly $size bytes
     * @param  resource  $out  written from its current position
     */
    public static function encrypt($plain, $out, string $key, string $fileId, int $size): void
    {
        StreamBytes::write($out, self::MAGIC);
        $count = self::count($size);
        for ($number = 0; $number < $count; $number++) {
            $piece = StreamBytes::upTo($plain, self::PIECE);
            if (strlen($piece) !== self::plainLength($size, $number)) {
                throw new RuntimeException('the file to seal is not as long as its size says');
            }
            $nonce = random_bytes(self::NONCE);
            StreamBytes::write($out, $nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($piece, self::context($fileId, $number, $count), $nonce, $key));
        }
        if (StreamBytes::upTo($plain, 1) !== '') {
            throw new RuntimeException('the file to seal is longer than its size says');
        }
    }

    /**
     * @param  resource  $sealed  the whole object
     * @return Generator<int, string> the plain bytes, piece by piece
     *
     * @throws FileUnavailable when the object was changed, cut off or belongs to another file
     */
    public static function decrypt($sealed, string $key, string $fileId, int $size): Generator
    {
        if (StreamBytes::upTo($sealed, strlen(self::MAGIC)) !== self::MAGIC) {
            throw FileUnavailable::damaged($fileId, 'not a file sealed in pieces');
        }
        $count = self::count($size);
        for ($number = 0; $number < $count; $number++) {
            yield self::openPiece(StreamBytes::upTo($sealed, self::sealedLength($size, $number)), $key, $fileId, $size, $number);
        }
        if (StreamBytes::upTo($sealed, 1) !== '') {
            throw FileUnavailable::damaged($fileId, 'bytes after the last piece');
        }
    }

    /**
     * Which bytes of the object hold the plain bytes $first to $last, both included.
     *
     * @return array{int, int}
     */
    public static function objectRange(int $size, int $first, int $last): array
    {
        $end = intdiv($last, self::PIECE);

        return [self::offset(intdiv($first, self::PIECE)), self::offset($end) + self::sealedLength($size, $end) - 1];
    }

    /**
     * The plain bytes $first to $last out of the bytes objectRange() named.
     *
     * @throws FileUnavailable when one of the pieces was changed, is short or belongs elsewhere
     */
    public static function open(string $sealed, string $key, string $fileId, int $size, int $first, int $last): string
    {
        $from = intdiv($first, self::PIECE);
        $plain = '';
        $at = 0;
        for ($number = $from; $number <= intdiv($last, self::PIECE); $number++) {
            $length = self::sealedLength($size, $number);
            $plain .= self::openPiece(substr($sealed, $at, $length), $key, $fileId, $size, $number);
            $at += $length;
        }

        return substr($plain, $first - $from * self::PIECE, $last - $first + 1);
    }

    private static function openPiece(string $sealed, string $key, string $fileId, int $size, int $number): string
    {
        $plain = strlen($sealed) === self::sealedLength($size, $number)
            ? sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($sealed, self::NONCE), self::context($fileId, $number, self::count($size)), substr($sealed, 0, self::NONCE), $key)
            : false;

        return is_string($plain) ? $plain : throw FileUnavailable::damaged($fileId, "piece {$number} is cut off or failed its authentication check");
    }

    private static function context(string $fileId, int $number, int $count): string
    {
        return "dorodi-piece:{$fileId}:{$number}:{$count}";
    }

    private static function count(int $size): int
    {
        return max(1, intdiv($size + self::PIECE - 1, self::PIECE));
    }

    private static function offset(int $number): int
    {
        return strlen(self::MAGIC) + $number * self::SEALED;
    }

    private static function plainLength(int $size, int $number): int
    {
        return min(self::PIECE, $size - $number * self::PIECE);
    }

    private static function sealedLength(int $size, int $number): int
    {
        return self::plainLength($size, $number) + self::SEALED - self::PIECE;
    }
}
