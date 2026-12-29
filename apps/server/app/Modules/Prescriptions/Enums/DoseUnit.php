<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Enums;

/** `prescription_items.dose_unit`. Liquids are in ml; there are no spoons (plan-WP-17 decision 5). */
enum DoseUnit: string
{
    case Tablet = 'tablet';
    case Capsule = 'capsule';
    case Ml = 'ml';
    case Drop = 'drop';
    case Puff = 'puff';
    case Sachet = 'sachet';
    case Suppository = 'suppository';
    case Unit = 'unit';
    case Application = 'application';
    case Ampoule = 'ampoule';

    /** Half of one can be taken. Everything else is counted whole, ml in tenths. */
    public function hasHalves(): bool
    {
        return in_array($this, [self::Tablet, self::Sachet, self::Suppository, self::Unit], true);
    }

    /** The pharmacy can count what the whole course needs (decision 29). */
    public function isCounted(): bool
    {
        return in_array($this, [self::Tablet, self::Capsule], true);
    }
}
