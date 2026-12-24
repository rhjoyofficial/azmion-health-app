<?php

declare(strict_types=1);

namespace App\Core\Files;

use RuntimeException;

/**
 * An upload FileStore will not keep. $reason is stable for API error codes and tests: type, size, active_content,
 * pdf_encrypted, pdf_unreadable, pdf_picture_too_large, pdf_pages; from ImageReencoder: image_too_small, image_too_large,
 * image_unreadable.
 * Messages never repeat the file's name (spec/03 section 8.6).
 */
final class FileRefused extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    /** @param list<string|int> $allowed */
    public static function type(?string $found, array $allowed): self
    {
        return new self('type', sprintf(
            'File type %s is not allowed; allowed: %s.',
            $found ?? 'unknown', implode(', ', array_map(strval(...), $allowed)),
        ));
    }

    public static function size(int $maxMb): self
    {
        return new self('size', "File is larger than {$maxMb} MB.");
    }

    public static function activeContent(): self
    {
        return new self('active_content', 'PDF holds active content (JavaScript, an embedded file, a form action or a link to run).');
    }

    /** The PDF is password-protected or encrypted: its content can not be checked until it is saved without one. */
    public static function pdfEncrypted(): self
    {
        return new self('pdf_encrypted', 'PDF is protected with a password or encryption. Save it again without a password and upload that copy.');
    }

    /** FileStore::storePdf(): more pages than the caller takes. */
    public static function pdfPages(int $maxPages): self
    {
        return new self('pdf_pages', "PDF has too many pages; at most {$maxPages} are allowed.");
    }

    /** The PDF could not be fully checked (unknown filter, broken or oversized compressed data): refused, not guessed. */
    public static function pdfUnreadable(string $why): self
    {
        return new self('pdf_unreadable', "PDF cannot be checked: {$why}.");
    }

    /** A picture in the PDF has more pixels than the viewer can draw, or all its pictures together take too much. */
    public static function pdfPictureTooLarge(): self
    {
        return new self('pdf_picture_too_large', 'A picture in this PDF is too large. Scan it again at a lower resolution (300 dpi is enough), or upload a photo of the page.');
    }

    /** ImageReencoder: a side of the picture is below what the caller accepts (read from the header). */
    public static function imageTooSmall(int $minSide): self
    {
        return new self('image_too_small', "Image is too small; each side must be at least {$minSide} px.");
    }

    /**
     * ImageReencoder: the picture's long side is above what the caller accepts, or it declares more pixels than
     * this server will decode. Read from the header, before any pixel is decoded.
     */
    public static function imageTooLarge(int $maxSide): self
    {
        return new self('image_too_large', "Image is too large; the long side can be at most {$maxSide} px.");
    }

    /** ImageReencoder: the header or the pixels cannot be read (broken, cut short, or not what the header says). */
    public static function imageUnreadable(): self
    {
        return new self('image_unreadable', 'Image cannot be read.');
    }
}
