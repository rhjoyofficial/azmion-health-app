<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Listeners;

use App\Core\Settings\SettingChanged;
use App\Core\Time\Clock;
use App\Modules\Foundation\Jobs\TwoStepRoleGuardJob;

/**
 * `two_step.roles_may_disable` changed (plan-WP-07 R11): queue TwoStepRoleGuardJob now, and once more at the change's
 * effective time when that is later (a value scheduled for next week is served from then on, with no other trigger).
 * The job is idempotent, so the extra runs (and the daily scheduled one) are harmless.
 */
final class TwoStepListChanged
{
    public const string KEY = 'two_step.roles_may_disable';

    public function __construct(private readonly Clock $clock) {}

    public function handle(SettingChanged $event): void
    {
        if ($event->key !== self::KEY) {
            return;
        }

        TwoStepRoleGuardJob::dispatch();
        if ($event->effectiveFrom->greaterThan($this->clock->now())) {
            TwoStepRoleGuardJob::dispatch()->delay($event->effectiveFrom);
        }
    }
}
