<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Takes the file GD writes, piece by piece as it is written, and keeps only what a picture needs
 * (ImageReencoder's last step). GD adds little of its own (a comment naming itself in a JPEG, the physical size
 * in a PNG), but "nothing but pixels" should not depend on the GD version.
 *
 * - PNG: the signature, then only the IHDR, PLTE, IDAT and IEND chunks; nothing after IEND.
 * - JPEG: the start marker, then every segment but the application blocks APP1 to APP15 (EXIF, XMP, colour
 *   profiles) and comments; from the start of scan on, the coded picture as it is. The JFIF header (APP0) stays.
 *
 * Why piece by piece (independent verification, finding B-2): the file used to be written into an output buffer,
 * copied out of it as a string and copied again while it was cut down, so a 67 MB PNG of noise was held three
 * times next to its pixels. Here the pieces are sorted as they arrive (`take()` is the output buffer's callback)
 * and the file exists once.
 *
 * @internal used only by ImageReencoder
 */
final class PixelsOnly
{
    /** The parts of a PNG a picture needs. Every other chunk (text, time, EXIF, colour profile, physical size) goes. */
    private const array PNG_CHUNKS = ['IHDR', 'PLTE', 'IDAT', 'IEND'];

    private const int START_OF_SCAN = 0xDA;

    private const int COMMENT = 0xFE;

    /** What is kept so far. */
    private string $kept = '';

    /** Bytes that arrived but are not a whole chunk or segment yet. */
    private string $pending = '';

    /** The signature (PNG) or the start marker (JPEG) has been taken. */
    private bool $started = false;

    /** PNG: IEND was seen. JPEG: the scan was reached, the rest is the coded picture. */
    private bool $complete = false;

    private bool $broken = false;

    public function __construct(private readonly string $type) {}

    /** A piece of the file, in the order GD writes it. Returns '' so that, as an output callback, it lets nothing through. */
    public function take(string $piece): string
    {
        if ($this->broken) {
            return '';
        }
        if ($this->type === 'image/png') {
            $this->pending .= $piece;
            $this->sortChunks();
        } elseif ($this->complete) {
            $this->kept .= $piece;
        } else {
            $this->pending .= $piece;
            $this->sortSegments();
        }

        return '';
    }

    /** The file cut down to its picture, or null when what was written is not one whole PNG or JPEG. */
    public function bytes(): ?string
    {
        return $this->complete && ! $this->broken && $this->pending === '' ? $this->kept : null;
    }

    private function sortChunks(): void
    {
        $at = 0;
        $size = strlen($this->pending);
        if (! $this->started) {
            if ($size < 8) {
                return;
            }
            $this->kept = substr($this->pending, 0, 8);
            $this->started = true;
            $at = 8;
        }
        while ($at + 12 <= $size) {
            $length = (ord($this->pending[$at]) << 24) | (ord($this->pending[$at + 1]) << 16) | (ord($this->pending[$at + 2]) << 8) | ord($this->pending[$at + 3]);
            if ($at + 12 + $length > $size) {
                break;
            }
            $chunk = substr($this->pending, $at + 4, 4);
            // Nothing after IEND is kept, whatever it is.
            if (! $this->complete && in_array($chunk, self::PNG_CHUNKS, true)) {
                $this->kept .= substr($this->pending, $at, 12 + $length);
            }
            $this->complete = $this->complete || $chunk === 'IEND';
            $at += 12 + $length;
        }
        $this->pending = substr($this->pending, $at);
    }

    private function sortSegments(): void
    {
        $at = 0;
        $size = strlen($this->pending);
        if (! $this->started) {
            if ($size < 2) {
                return;
            }
            $this->kept = substr($this->pending, 0, 2);
            $this->started = true;
            $at = 2;
        }
        while ($at + 4 <= $size) {
            $marker = ord($this->pending[$at + 1]);
            $length = (ord($this->pending[$at + 2]) << 8) | ord($this->pending[$at + 3]);
            if ($this->pending[$at] !== "\xFF" || $length < 2) {
                $this->broken = true;

                return;
            }
            if ($marker === self::START_OF_SCAN) {
                $this->kept .= substr($this->pending, $at);
                $this->pending = '';
                $this->complete = true;

                return;
            }
            if ($at + 2 + $length > $size) {
                break;
            }
            if (! ($marker >= 0xE1 && $marker <= 0xEF) && $marker !== self::COMMENT) {
                $this->kept .= substr($this->pending, $at, 2 + $length);
            }
            $at += 2 + $length;
        }
        $this->pending = substr($this->pending, $at);
    }
}
