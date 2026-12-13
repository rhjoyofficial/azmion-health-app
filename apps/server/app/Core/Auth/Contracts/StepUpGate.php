<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

/**
 * Has the signed-in person confirmed it is them (PIN or authenticator code) within `sessions.step_up_minutes` on
 * this device session (plan-WP-07 decision 25)? Read by SettingsService::set() for the definitions marked
 * `needs_step_up` and by the `step_up` middleware. Bound to a default that always says no until Foundation plugs in.
 */
interface StepUpGate
{
    public function isFresh(): bool;
}
