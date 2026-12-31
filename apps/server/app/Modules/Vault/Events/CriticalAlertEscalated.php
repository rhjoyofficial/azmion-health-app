<?php

declare(strict_types=1);

namespace App\Modules\Vault\Events;

use App\Modules\Vault\Support\EscalationReason;
use Illuminate\Foundation\Events\Dispatchable;

/** No doctor has answered an alert, and the patient's side was told. Sent after the commit; our people listen for the task to call (FL-44). */
final readonly class CriticalAlertEscalated
{
    use Dispatchable;

    public function __construct(public string $alertId, public EscalationReason $reason) {}
}
