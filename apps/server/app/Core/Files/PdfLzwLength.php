<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * How many bytes LZW data stands for, piece by piece, without making them: see PdfPicture. Only the length of each code
 * is kept. It counts as the viewer (pdf.js) decodes: the one code that is not in the table yet is the sequence before and
 * one byte more, and a full table takes no new codes. A code further on means wrong data, and readers go on differently.
 */
final class PdfLzwLength
{
    private const int CLEAR = 256;

    private const int END = 257;

    private const int FULL = 4096;

    /** 1 when codes get longer one code early, as nearly all files have it. */
    private int $early;

    private int $kept = 0;

    private int $bits = 0;

    private int $width = 9;

    private int $next = 258;

    /** The length of the sequence before; 0 after a clear code. */
    private int $before = 0;

    /** @var array<int, int> code => length, from 258 on */
    private array $lengths = [];

    private bool $ended = false;

    /** @param array<string, list<string>> $parameters */
    public function __construct(array $parameters)
    {
        $early = $parameters['EarlyChange'] ?? ['1'];
        if ($early !== ['0'] && $early !== ['1']) {
            throw FileRefused::pdfUnreadable('LZW data with an unknown /EarlyChange');
        }
        $this->early = (int) $early[0];
    }

    public function add(string $bytes): int
    {
        if ($this->ended) {
            return 0;
        }
        $total = 0;
        [$kept, $bits, $width, $next, $before] = [$this->kept, $this->bits, $this->width, $this->next, $this->before];
        for ($at = 0, $end = strlen($bytes); $at < $end; $at++) {
            $kept = ($kept << 8 | ord($bytes[$at])) & 0xFFFFFF;
            $bits += 8;
            if ($bits < $width) {
                continue;
            }
            $bits -= $width;
            $code = $kept >> $bits & (1 << $width) - 1;
            if ($code === self::CLEAR) {
                [$width, $next, $before, $this->lengths] = [9, 258, 0, []];

                continue;
            }
            if ($code === self::END) {
                $this->ended = true;
                break;
            }
            if ($code > $next || ($code === $next && $before === 0)) {
                throw FileRefused::pdfUnreadable('broken LZW data');
            }
            $length = $code < self::CLEAR ? 1 : ($this->lengths[$code] ?? $before + 1);
            if ($before > 0) {
                if ($next < self::FULL) {
                    $this->lengths[$next] = $before + 1;
                }
                $next++;
                if ($next + $this->early === 1 << $width && $width < 12) {
                    $width++;
                }
            }
            $before = $length;
            $total += $length;
        }
        [$this->kept, $this->bits, $this->width, $this->next, $this->before] = [$kept, $bits, $width, $next, $before];

        return $total;
    }
}
