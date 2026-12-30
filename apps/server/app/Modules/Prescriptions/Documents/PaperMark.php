<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Documents;

use Carbon\CarbonImmutable;

/** What a later print says in a thick frame (plan-WP-17 decisions 30 and 31). The stored file itself never carries one. */
final readonly class PaperMark
{
    /** @param  'replaced'|'cancelled'|'printed_again'  $kind */
    private function __construct(public string $kind, public CarbonImmutable $at) {}

    public static function replaced(CarbonImmutable $at): self
    {
        return new self('replaced', $at);
    }

    public static function cancelled(CarbonImmutable $at): self
    {
        return new self('cancelled', $at);
    }

    public static function printedAgain(CarbonImmutable $at): self
    {
        return new self('printed_again', $at);
    }
}
