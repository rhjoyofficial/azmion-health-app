<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Listeners;

use App\Core\Settings\SettingChanged;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Support\MoveWait;
use App\Modules\Foundation\Support\SecurityNotices;

/**
 * `accounts.phone_move_wait_hours` was set to less than a day (review RW8D2, L-6): every active admin hears it. The wait is
 * the time an owner has to stop a theft, and one admin alone can shorten it.
 */
final class MoveWaitShortened
{
    public function __construct(private readonly SettingsService $settings) {}

    public function handle(SettingChanged $event): void
    {
        if ($event->key !== 'accounts.phone_move_wait_hours') {
            return;
        }
        $hours = $this->settings->int('accounts.phone_move_wait_hours');
        if ($hours >= MoveWait::A_DAY) {
            return;
        }
        foreach (SecurityNotices::activeAdmins() as $admin) {
            SecurityNotices::sendAfterCommit($admin, 'accounts.phone_move_wait_short', ['hours' => $hours]);
        }
    }
}
