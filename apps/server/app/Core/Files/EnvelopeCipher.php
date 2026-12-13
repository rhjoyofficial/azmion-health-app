<?php

declare(strict_types=1);

namespace App\Core\Files;

use Generator;
use RuntimeException;

/**
 * App-level encryption of one object (spec/01 section 9.1 "envelope"): libsodium secretstream XChaCha20-Poly1305,
 * an AEAD that works chunk by chunk, so a 200 MB upload never sits in memory and a reader can stream it.
 * Each chunk is authenticated, chunks cannot be reordered, and the last one carries a FINAL tag, so a cut-off
 * object is refused, not served short. The file id is bound in as associated data: an object copied under
 * another row's key does not open.
 *
 * Object layout: "BHF1" (format version) | 24-byte stream header | chunks of (up to 64 KiB + 17 bytes).
 */
final class EnvelopeCipher
{
    private const string MAGIC = 'BHF1';

    private const int CHUNK = 65536;

    public static function newKey(): string
    {
        return sodium_crypto_secretstream_xchacha20poly1305_keygen();
    }

    /**
     * @param  resource  $plain  read to the end
     * @param  resource  $out  written from its current position
     */
    public static function encrypt($plain, $out, string $key, string $fileId): void
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        self::write($out, self::MAGIC.$header);

        // Read one chunk ahead: the chunk with nothing after it gets the FINAL tag.
        $chunk = self::readUpTo($plain, self::CHUNK);
        while (true) {
            $next = self::readUpTo($plain, self::CHUNK);
            $tag = $next === ''
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            self::write($out, sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, self::context($fileId), $tag));
            if ($next === '') {
                break;
            }
            $chunk = $next;
        }
        sodium_memzero($state);
    }

    /**
     * @param  resource  $cipher
     * @return Generator<int, string> the plain bytes, chunk by chunk
     *
     * @throws FileUnavailable when the object was changed, cut off or belongs to another file
     */
    public static function decrypt($cipher, string $key, string $fileId): Generator
    {
        $head = self::readUpTo($cipher, strlen(self::MAGIC) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (! str_starts_with($head, self::MAGIC) || strlen($head) !== 28) {
            throw FileUnavailable::damaged($fileId, 'not an envelope object');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($head, strlen(self::MAGIC)), $key);

        while (true) {
            $sealed = self::readUpTo($cipher, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
            if ($sealed === '') {
                throw FileUnavailable::damaged($fileId, 'cut off before its last chunk');
            }
            $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed, self::context($fileId));
            if ($opened === false) {
                throw FileUnavailable::damaged($fileId, 'a chunk failed its authentication check');
            }
            [$plain, $tag] = $opened;
            yield $plain;

            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if (self::readUpTo($cipher, 1) !== '') {
                    throw FileUnavailable::damaged($fileId, 'bytes after the last chunk');
                }

                return;
            }
        }
    }

    private static function context(string $fileId): string
    {
        return 'biohealth-file:'.$fileId;
    }

    /**
     * Network streams may return fewer bytes than asked: keep reading until $length bytes or the end.
     *
     * @param  resource  $stream
     */
    private static function readUpTo($stream, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length && ! feof($stream)) {
            $read = fread($stream, max(1, $length - strlen($buffer)));
            if ($read === false) {
                throw new RuntimeException('reading a file stream failed');
            }
            if ($read === '') {
                break;
            }
            $buffer .= $read;
        }

        return $buffer;
    }

    /** @param resource $stream */
    private static function write($stream, string $bytes): void
    {
        if (fwrite($stream, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('writing a file stream failed');
        }
    }
}
