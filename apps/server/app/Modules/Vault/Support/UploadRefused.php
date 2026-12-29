<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use Illuminate\Contracts\Debug\ShouldntReport;
use InvalidArgumentException;
use RuntimeException;

/**
 * An upload, or one page of it, that the vault does not take (plan-WP-18 decisions 7, 9 and 13). $reason is the problem code
 * the app shows words for, $status its HTTP status. Never holds anything of the file: its name and bytes are health data.
 */
final class UploadRefused extends RuntimeException implements ShouldntReport
{
    /**
     * Reason => HTTP status, and whether it ends the whole upload. A file that is not what it must be ends it; a page of
     * the wrong size does not, so page 19 of 20 does not cost the first 18.
     */
    public const array REASONS = [
        'page_too_large' => [422, false],
        'page_too_wide' => [422, false],
        'image_too_small' => [422, false],
        'cannot_reach_target' => [422, false],
        'wrong_type' => [422, true],
        'image_unreadable' => [422, true],
        'busy_try_again' => [503, false],
        'one_upload_at_a_time' => [429, false],
        'upload_closed' => [409, false],
        'not_from_pdf' => [409, false],
        'pdf_not_kept' => [422, false],
    ];

    /**
     * @param  int|null  $retryAfter  seconds after which the same request may work
     * @param  string|null  $why  for `pdf_not_kept`: the reason of FileRefused
     */
    private function __construct(
        public readonly string $reason,
        public readonly int $status,
        public readonly bool $endsSession,
        public readonly ?int $retryAfter,
        public readonly ?string $why,
    ) {
        parent::__construct($why === null ? $reason : "{$reason}: {$why}");
    }

    public static function because(string $reason, ?int $retryAfter = null, ?string $why = null): self
    {
        [$status, $endsSession] = self::REASONS[$reason] ?? throw new InvalidArgumentException("unknown reason: {$reason}");

        return new self($reason, $status, $endsSession, $retryAfter, $why);
    }
}
