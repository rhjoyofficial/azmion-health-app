<?php

declare(strict_types=1);

namespace App\Core\Settings;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A setting was changed (plan-WP-07 R11): dispatched by SettingsService::set() after its transaction commits, so a
 * listener never acts on a change that rolled back. effectiveFrom is when the new value is served (now or later):
 * a listener that must act when the value takes effect queues its work for that moment. No value travels here; a
 * listener reads the setting itself (a sensitive value never sits in a queued payload).
 */
final class SettingChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly string $key,
        public readonly CarbonImmutable $effectiveFrom,
        public readonly string $scopeType,
        public readonly ?string $scopeId,
    ) {}
}
