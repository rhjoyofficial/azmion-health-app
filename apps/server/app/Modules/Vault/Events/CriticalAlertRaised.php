<?php

declare(strict_types=1);

namespace App\Modules\Vault\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A dangerous value waits for a doctor of this shift. Sent after the commit, without a word about the value or the person. */
final readonly class CriticalAlertRaised
{
    use Dispatchable;

    public function __construct(public string $alertId, public string $dutyShiftId) {}
}
