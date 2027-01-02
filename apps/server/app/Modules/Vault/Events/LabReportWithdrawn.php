<?php

declare(strict_types=1);

namespace App\Modules\Vault\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A report was taken back (plan-WP-22 decision 17). `wrong_person` is a breach of the data of somebody else, whoever has opened it: the
 * reading of the own side is not logged, so nobody can say that it was not read. WP-24 makes the incident of it.
 */
final readonly class LabReportWithdrawn implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<string>  $doctorUserIds  the logins of the doctors who have opened it */
    public function __construct(public string $itemId, public string $orderId, public string $personId, public string $reason, public array $doctorUserIds) {}
}
