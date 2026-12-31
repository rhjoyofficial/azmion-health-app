<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Ui\Words;

/**
 * What the danger check answered when a value was saved (`observations.danger_check`, plan-WP-18 decision 25 d). It is kept, because the
 * limits, the settings and the list of values may have changed when somebody asks later.
 */
enum DangerAnswer: string
{
    /** Held against a complete, published list. */
    case Checked = 'checked';

    /** Such a value has no danger limits. */
    case NoLimits = 'no_limits';

    /** The limits are those of an adult, and this person was younger. */
    case AgeNotCovered = 'age_not_covered';

    /** Dangerous, but too long ago to call a doctor now. */
    case TooOld = 'too_old';

    /** Dangerous and new, and no doctor was told. */
    case NotSent = 'not_sent';

    /** The words that stand beside such a value on every page, for the patient and the doctor; null when there is nothing to say. */
    public function words(?string $date = null): ?string
    {
        return match ($this) {
            self::Checked, self::NoLimits => null,
            default => Words::get("vault_values.danger.{$this->value}", ['date' => $date ?? '']),
        };
    }
}
