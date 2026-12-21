<?php

declare(strict_types=1);

namespace App\Core\Settings\Warnings;

use App\Core\Settings\ConfirmWarning;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\WarningText;

/**
 * spec/08 check 9 (plan-WP-09 decision 8): an instant consult that never started refunds less than the whole fee.
 * Allowed, but the admin is told what a patient then gets back.
 */
final class InstantQueueRefundWarning implements ConfirmWarning
{
    public const string KEY = 'refunds.instant_queue_timeout_bp';

    private const int WHOLE_FEE_BP = 10000;

    public function keys(): array
    {
        return [self::KEY];
    }

    public function warnings(string $key, mixed $value, SettingScope $scope, SettingsService $settings): array
    {
        if (! is_int($value) || $value >= self::WHOLE_FEE_BP) {
            return [];
        }
        // Basis points as a percent with at most two decimals, trailing zeros dropped (9000 = 90, 9050 = 90.5).
        $percent = rtrim(rtrim(number_format($value / 100, 2, '.', ''), '0'), '.');

        return [new WarningText('admin_settings.warning.instant_queue_refund', ['percent' => $percent])];
    }
}
