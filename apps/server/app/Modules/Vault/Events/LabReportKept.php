<?php

declare(strict_types=1);

namespace App\Modules\Vault\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A lab has put a report into the record of the person of its order (plan-WP-22 decision 15). Ids only. */
final readonly class LabReportKept implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $itemId, public string $orderId, public string $personId) {}
}
