<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Files\FileRefused;
use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The photo of a lost-number request cannot be kept (plan-WP-08 decision 37): 422 `evidence_refused` with the reason of the
 * re-encoder and one sentence per reason. It says nothing about the old number, which has not been read at that point, and
 * never the file's name.
 */
final class EvidenceRefused extends RuntimeException implements ShouldntReport
{
    public const string FIELD = 'evidence';

    /** The reasons with a sentence of their own; any other gets the general one. */
    private const array REASONS = ['type', 'image_too_large', 'image_too_small', 'image_unreadable'];

    private function __construct(public readonly string $reason)
    {
        parent::__construct("evidence_refused: {$reason}");
    }

    public static function because(FileRefused $refused): self
    {
        return new self($refused->reason);
    }

    public function words(): string
    {
        return Words::get(in_array($this->reason, self::REASONS, true) ? "accounts_errors.evidence_refused_reason.{$this->reason}" : 'accounts_errors.evidence_refused');
    }

    public function render(Request $request): Response
    {
        if ($request->header('X-Inertia') !== null && ! $request->is('api/*')) {
            return redirect()->back(303)->withErrors([self::FIELD => $this->words()]);
        }

        return ProblemDetails::response($request, 422, 'evidence_refused', Words::get('accounts_errors.evidence_refused'), $this->words(),
            ['reason' => $this->reason, 'errors' => [self::FIELD => [$this->words()]]]);
    }
}
