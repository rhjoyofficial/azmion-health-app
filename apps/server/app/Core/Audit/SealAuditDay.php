<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Nightly AuditSealJob (spec/01 section 7: 00:10 Dhaka, 5 tries). Seals the given Dhaka day, or yesterday when none
 * is given, plus any earlier day a missed night left unsealed. Re-running is harmless.
 */
final class SealAuditDay implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 1800, 3600];

    public function __construct(public readonly ?string $day = null) {}

    public function handle(AuditSealer $sealer): void
    {
        $sealer->sealThrough($this->day ?? $sealer->yesterday());
    }
}
