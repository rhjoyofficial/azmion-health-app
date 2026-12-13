<?php

declare(strict_types=1);

namespace App\Core\Files;

use RuntimeException;

/**
 * An upload FileStore will not keep. $reason is stable for API error codes and tests: type, size, active_content,
 * pdf_encrypted, pdf_unreadable.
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

    /** The PDF could not be fully checked (unknown filter, broken or oversized compressed data): refused, not guessed. */
    public static function pdfUnreadable(string $why): self
    {
        return new self('pdf_unreadable', "PDF cannot be checked: {$why}.");
    }
}
