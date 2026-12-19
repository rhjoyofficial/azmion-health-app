<?php

declare(strict_types=1);

namespace App\Core\Settings;

use RuntimeException;

/**
 * The setting is marked `needs_step_up` and the person has not confirmed it is them recently (plan-WP-07 decision
 * 31, spec/08 section 0). The HTTP layer answers 403 problem `step_up_required` and opens the step-up dialog.
 */
final class StepUpRequired extends RuntimeException
{
    public static function forSetting(string $key): self
    {
        return new self("step_up_required: {$key} needs a fresh step-up");
    }
}
