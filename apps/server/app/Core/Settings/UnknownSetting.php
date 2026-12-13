<?php

declare(strict_types=1);

namespace App\Core\Settings;

use LogicException;

/** The key has no row in `setting_definitions` (spec/08 is the one list of keys). */
final class UnknownSetting extends LogicException
{
    public static function key(string $key): self
    {
        return new self("No setting definition for {$key}");
    }
}
