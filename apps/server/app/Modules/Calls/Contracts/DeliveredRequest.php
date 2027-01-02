<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

use Carbon\CarbonImmutable;

/** A request for an older recording that was approved and delivered (plan-WP-16 decision 36): a new window, on the same page. */
final readonly class DeliveredRequest
{
    public function __construct(public string $requestId, public CarbonImmutable $until) {}
}
