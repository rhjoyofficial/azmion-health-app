<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use Carbon\CarbonImmutable;

/**
 * What a notice says about one place: it came or went, and when (plan-WP-16 decision 9). It is speed and never truth: only a time that
 * fits what the look saw is taken from it.
 */
final readonly class HookHint
{
    public function __construct(public string $identity, public CarbonImmutable $leftAt) {}
}
