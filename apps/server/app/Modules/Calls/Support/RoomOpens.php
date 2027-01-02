<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** From when somebody may come into the room of a call: `calls.open_before_minutes` before its time; for "a doctor now" when a doctor said yes. */
final readonly class RoomOpens
{
    public function __construct(private SettingsService $settings) {}

    public function at(CarbonImmutable $start, bool $isInstant = false): CarbonImmutable
    {
        return $start->subMinutes($isInstant ? 0 : $this->settings->int('calls.open_before_minutes'));
    }
}
