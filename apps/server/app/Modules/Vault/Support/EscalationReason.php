<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** Why the patient's side was told that no doctor has answered (`critical_alerts.escalation`, plan-WP-18 decisions 30, 34 and 35). */
enum EscalationReason: string
{
    /** Nobody was on duty when it was raised. */
    case NoShift = 'no_shift';
    case NotAcknowledged = 'not_acknowledged';

    /** A doctor took it and wrote no outcome. */
    case NoOutcome = 'no_outcome';

    /** A doctor called and reached nobody. */
    case NotReached = 'not_reached';
}
