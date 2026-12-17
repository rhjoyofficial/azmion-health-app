<?php

declare(strict_types=1);

namespace App\Core\Database\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A PostgreSQL bytea column as raw bytes in PHP (blind indexes `*_hash`, device fingerprints).
 * Written as PostgreSQL's hex text form ('\x' + hex), which travels safely through PDO as an ordinary string
 * (raw bytes would hit the UTF-8 check); read back from either a stream or the hex form.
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

    /** A value read from a bytea column (stream or hex text) -> raw bytes. */
    public static function bytes(mixed $value): ?string
    {
        if (is_resource($value)) {
            // Eloquent keeps the same stream in the attributes and calls the cast on every read, so read it from
            // the start each time; reading from where the last read stopped returned '' the second time.
            if (stream_get_meta_data($value)['seekable']) {
                rewind($value);
            }
            $value = stream_get_contents($value);
        }

        if ($value === null || $value === false) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('Not a bytea value.');
        }

        if (str_starts_with($value, '\x')) {
            $decoded = hex2bin(substr($value, 2));
            if ($decoded === false) {
                throw new InvalidArgumentException('Malformed bytea hex value.');
            }

            return $decoded;
        }

        return $value;
    }
}
