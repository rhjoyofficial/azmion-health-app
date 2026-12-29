<?php

declare(strict_types=1);

namespace App\Core\Settings\Warnings;

use App\Core\Notify\Models\Notification;
use App\Core\Notify\NoticeRules;
use App\Core\Settings\Checks\SmsByNotice;
use App\Core\Settings\ConfirmWarning;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\WarningText;
use App\Core\Time\Clock;

/**
 * plan-WP-15 decision 10: before an SMS of a notice is switched on or off, the dialog shows how many of these notices were written in
 * the last 7 days, so the admin sees what it will cost or whom it will no longer reach. Off for a changed booking: the office calls.
 */
final class SmsByNoticeCost implements ConfirmWarning
{
    private const int DAYS = 7;

    public function __construct(private readonly Clock $clock) {}

    public function keys(): array
    {
        return [SmsByNotice::KEY];
    }

    public function warnings(string $key, mixed $value, SettingScope $scope, SettingsService $settings): array
    {
        $today = $settings->fresh(SmsByNotice::KEY);
        if (! is_array($value) || ! is_array($today)) {
            return [];
        }
        $warnings = [];
        foreach ($value as $name => $isOn) {
            if (! array_key_exists($name, $today) || $isOn === $today[$name]) {
                continue;
            }
            $warnings[] = new WarningText('admin_settings.warning.sms_by_notice', ['name' => $name, 'count' => $this->written((string) $name)]);
            if ($name === 'booking_changed' && $isOn === false) {
                $warnings[] = new WarningText('admin_settings.warning.sms_booking_changed_off');
            }
        }

        return $warnings;
    }

    private function written(string $name): int
    {
        return Notification::query()->whereIn('template_key', NoticeRules::keysOf($name))
            ->where('created_at', '>', $this->clock->now()->subDays(self::DAYS)->format('Y-m-d H:i:s.uP'))->count();
    }
}
