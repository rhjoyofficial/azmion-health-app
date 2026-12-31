<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Carbon\CarbonImmutable;

/** A code that was read out and used up (HoldUsedCode): to which number it went, and when it was proved. */
final readonly class UsedCode
{
    /** @param  string  $phoneHash  raw bytes */
    public function __construct(public string $id, public string $phoneHash, public CarbonImmutable $provedAt) {}
}
