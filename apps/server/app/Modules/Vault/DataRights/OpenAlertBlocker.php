<?php

declare(strict_types=1);

namespace App\Modules\Vault\DataRights;

use App\Core\DataRights\ErasureBlocker;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertOutcome;

/**
 * Nobody is deleted while a doctor still has a dangerous value of theirs open (plan-WP-18 decision 63): the message about it would be cut
 * off. Asked under the lock on the person that every new alert takes too.
 */
final class OpenAlertBlocker implements ErasureBlocker
{
    public const string WORD = 'open_critical_alert';

    public function blocks(string $personId): ?string
    {
        return AlertOutcome::open(CriticalAlert::query())->whereIn('observation_id', Observation::query()->select('id')->where('person_id', $personId)->where('is_critical', true))->exists()
            ? self::WORD : null;
    }
}
