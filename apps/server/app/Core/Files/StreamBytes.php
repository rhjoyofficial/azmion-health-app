<?php

declare(strict_types=1);

namespace App\Core\Files;

use RuntimeException;

/** Reading and writing a stream in full: a stream from the network may give fewer bytes than asked for. */
final class StreamBytes
{
    /**
     * $length bytes, or what is left until the end.
     *
     * @param  resource  $stream
     */
    public static function upTo($stream, int $length): string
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
    public static function write($stream, string $bytes): void
    {
        if (fwrite($stream, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('writing a file stream failed');
        }
    }
}
