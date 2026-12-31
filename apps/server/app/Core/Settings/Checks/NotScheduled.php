<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * Brand and spec settings take effect now only (plan-WP-09 decision 10). A scheduled colour or logo would change the
 * look of every page with nobody watching the result, and a sample-mode switch-off saved for later would let a
 * single-person publish slip in before it (RT-14). set() and clear() call it directly (not a tagged cross check:
 * it looks at the effective time, not at the value).
 * A setting that needs a second person (plan-WP-13 decision 47) counts from the moment that person agrees.
 */
final class NotScheduled
{
    /** The step-up classes that are never scheduled. */
    public const array CLASSES = ['brand', 'spec'];

    public static function problem(SettingDefinition $definition, CarbonImmutable $effectiveFrom, CarbonImmutable $now): ?string
    {
        $onlyNow = in_array($definition->step_up_class, self::CLASSES, true) || in_array($definition->key, SettingsService::SECOND_PERSON_KEYS, true)
            || str_starts_with($definition->key, KeepsLess::TIMES);
        if (! $onlyNow || ! $effectiveFrom->greaterThan($now)) {
            return null;
        }

        return 'cannot be scheduled: it takes effect now only';
    }
}
