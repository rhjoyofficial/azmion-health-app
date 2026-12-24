<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;

/**
 * Which doctors a guest may see (BR-03): the one place that says it, and every public read asks it. `is_bookable` alone is
 * not enough: it is taken away by a night job, and a doctor whose registration has ended may not stand in the list until that
 * job ran. No end date means no valid registration, and the comparison leaves it out. A doctor whose login is locked or closed
 * can answer nobody (DoctorsOnDuty asks the same), so they are out until it is unlocked.
 */
final class ListedDoctors
{
    public function __construct(private readonly Clock $clock) {}

    /** @return array{literal-string, list<string>} the condition over `doctors` as `d`, and its values */
    public function rule(): array
    {
        return ["d.is_bookable AND d.credentials_valid_until >= ?::date AND EXISTS (SELECT 1 FROM users lu WHERE lu.id = d.user_id AND lu.status = 'active')",
            [DhakaTime::date($this->clock->now())]];
    }
}
