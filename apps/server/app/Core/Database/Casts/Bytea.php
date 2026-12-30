<?php

declare(strict_types=1);

namespace App\Core\Database\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A PostgreSQL bytea column as raw bytes in PHP (blind indexes `*_hash`, device fingerprints).
 * Written as PostgreSQL's hex text form ('\x' + hex), which travels safely through PDO as an ordinary string
 * (raw bytes would hit the UTF-8 check); read back from a stream (saved) or from that text (set, not saved yet).
 * For a where() on such a column use Bytea::literal($bytes).
 *
 * @implements CastsAttributes<string|null, mixed>
 */
final class Bytea implements CastsAttributes
{
    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::bytes($value);
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Column [{$key}] takes raw bytes as a string.");
        }

        return self::literal($value);
    }

    /** Raw bytes -> the hex text form PostgreSQL reads as bytea. */
    public static function literal(string $bytes): string
    {
        return '\x'.bin2hex($bytes);
    }

    /**
     * A value of a bytea column -> raw bytes. A stream is what PDO reads: it holds the raw bytes already, and one value in
     * 65,536 begins with the very two bytes that start the hex text form, so a stream is never decoded. A string is what
     * set() wrote and nobody has saved yet: the hex text form. Any other string is given back as it is.
     */
    public static function bytes(mixed $value): ?string
    {
        if (is_resource($value)) {
            // Eloquent keeps the same stream in the attributes and calls the cast on every read, so read it from
            // the start each time; reading from where the last read stopped returned '' the second time.
            if (stream_get_meta_data($value)['seekable']) {
                rewind($value);
            }
            $raw = stream_get_contents($value);

            return $raw === false ? null : $raw;
        }

        if ($value === null || $value === false) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('Not a bytea value.');
        }

        return preg_match('/\A\\\\x((?:[0-9a-f]{2})*)\z/i', $value, $hex) === 1 ? (string) hex2bin($hex[1]) : $value;
    }
}
