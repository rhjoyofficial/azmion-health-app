<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Ui\WaitingWork;
use App\Models\User;

/** The number beside "Critical value alerts" in the menu of the console (plan-WP-18 decision 31). */
final readonly class AlertsWaiting implements WaitingWork
{
    public function __construct(private OpenAlertCount $open) {}

    public function waitingFor(User $staff): array
    {
        return ['critical-alerts' => $this->open->onThisPage($staff)->open ?? 0];
    }
}
