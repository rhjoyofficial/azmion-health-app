<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Vault\Actions\Alerts\ShowPatientAlert;

/**
 * Which alerts of a dangerous value a notice may still lead this login to (plan-WP-15 decision 16): those whose page opens for it today. A
 * notice to a doctor on duty names no person (AlertNotices), one to the patient's side does.
 */
final readonly class NoticedAlerts
{
    public function __construct(private ShowPatientAlert $alerts, private AlertDesk $desk) {}

    /**
     * @param  array<string, string|null>  $alerts  id of the alert => the person the notice names
     * @return list<string> the alerts it may still open
     */
    public function of(User $reader, array $alerts): array
    {
        if ($reader->account_kind === 'doctor') {
            return $this->desk->readable($reader, array_keys($alerts));
        }
        $open = [];
        foreach (array_unique(array_filter($alerts)) as $personId) {
            $open = [...$open, ...$this->alerts->readable($reader, $personId, array_keys($alerts, $personId, true))];
        }

        return $open;
    }
}
