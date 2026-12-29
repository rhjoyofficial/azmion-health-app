<?php

declare(strict_types=1);

namespace App\Core\Files;

/** How many bytes run length data (RunLengthDecode) stands for, piece by piece, without making them: see PdfPicture. */
final class PdfRunLength
{
    /** Bytes that belong to the run before and are no length. */
    private int $skip = 0;

    private bool $ended = false;

    public function add(string $bytes): int
    {
        [$total, $end] = [0, strlen($bytes)];
        for ($at = 0; $at < $end && ! $this->ended; $at++) {
            if ($this->skip > 0) {
                $passed = min($this->skip, $end - $at);
                $this->skip -= $passed;
                $at += $passed - 1;

                continue;
            }
            $length = ord($bytes[$at]);
            $this->ended = $length === 128;
            // 0 to 127: that many bytes and one more follow; 129 to 255: the next byte, 257 minus that many times.
            $this->skip = $length < 128 ? $length + 1 : 1;
            $total += $this->ended ? 0 : ($length < 128 ? $length + 1 : 257 - $length);
        }

        return $total;
    }
}
