<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use App\Core\Settings\SettingsService;

/**
 * One wrong number in a setting must never empty the vault (plan-WP-25 decision 9): above so many rows, or above such a part of the
 * table, a run deletes nothing until an admin has looked. A handful of rows never stops, else a small table would stand still.
 */
final readonly class RetentionBrake
{
    public function __construct(private SettingsService $settings) {}

    /** @return 'brake_rows'|'brake_percent'|null why this run stops */
    public function stops(RetentionCount $count): ?string
    {
        if ($count->due <= $this->settings->int('retention.brake_least_rows')) {
            return null;
        }
        if ($count->due > $this->settings->int('retention.brake_rows')) {
            return 'brake_rows';
        }

        return $count->due * 100 > $count->total * $this->settings->int('retention.brake_percent') ? 'brake_percent' : null;
    }
}
