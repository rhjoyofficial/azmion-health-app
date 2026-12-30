<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Sample\SampleMode;
use App\Core\Settings\SettingsService;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * May anybody come into a call at all (plan-WP-16 decision 8 and "Rollback")? The switch `calls.enabled`, and, until WP-16b brings the
 * recorder, two locks: a call without a recording exists on a practice machine only. Asked at the token, "Start", the ring and "call
 * again", or a phone would ring for a call that cannot be. What cannot be read counts as shut.
 *
 * WP-16b takes the two locks away in the pull request that brings the recorder; the switch stays.
 */
final class PracticeLock
{
    private const array ENVIRONMENTS = ['local', 'testing'];

    public function __construct(private readonly SettingsService $settings, private readonly SampleMode $sample, private readonly Application $app) {}

    public function isOpen(): bool
    {
        return $this->problem() === null;
    }

    /** @throws CallProblem practice_only or call_service_unavailable (503) */
    public function assertOpen(): void
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw $problem;
        }
    }

    private function problem(): ?CallProblem
    {
        try {
            if (! in_array($this->app->environment(), self::ENVIRONMENTS, true) || ! $this->sample->isOn()) {
                return new CallProblem('practice_only', 503);
            }

            return $this->settings->bool('calls.enabled') ? null : CallProblem::away();
        } catch (Throwable) {
            return CallProblem::away();
        }
    }
}
