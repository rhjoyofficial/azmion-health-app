<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * One piece of a file, read from a `Range` header (plan-WP-10 decision 24a; RFC 9110 section 14): both ends included, cut
 * to the end of the file and to the largest piece the caller sends at once. A player asks for the rest by itself.
 */
final readonly class ByteRange
{
    /** More digits than this could pass the largest integer; no file is that long. */
    private const int MAX_DIGITS = 18;

    private function __construct(public int $first, public int $last) {}

    /** Null for a start at or past the end, for several pieces and for anything malformed: the caller answers 416. */
    public static function read(string $header, int $size, int $maxLength): ?self
    {
        if (preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/i', $header, $part) !== 1) {
            return null;
        }
        [, $from, $to] = $part;

        if ($from === '') {
            // "The last n bytes"; a longer n than the file is the whole file.
            if ($to === '' || self::number($to) === 0) {
                return null;
            }
            $first = max(0, $size - self::number($to));
            $last = $size - 1;
        } else {
            $first = self::number($from);
            $last = $to === '' ? $size - 1 : self::number($to);
            if ($last < $first) {
                return null;
            }
        }

        return $first >= $size ? null : new self($first, min($last, $size - 1, $first + $maxLength - 1));
    }

    public function length(): int
    {
        return $this->last - $this->first + 1;
    }

    private static function number(string $digits): int
    {
        return strlen(ltrim($digits, '0')) > self::MAX_DIGITS ? PHP_INT_MAX : (int) $digits;
    }
}
