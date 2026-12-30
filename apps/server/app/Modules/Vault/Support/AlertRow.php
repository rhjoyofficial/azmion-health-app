<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\CriticalAlert;
use Illuminate\Support\Facades\DB;

/** The lock of one alert, always after the lock of its person (plan-WP-18 decision 28). */
final class AlertRow
{
    /** The alert as it is under the lock. A write, for the reason PersonRow::lock() gives. */
    public static function lock(string $alertId): ?CriticalAlert
    {
        return DB::update('UPDATE critical_alerts SET updated_at = updated_at WHERE id = ?', [$alertId]) === 0 ? null : CriticalAlert::query()->find($alertId);
    }
}
