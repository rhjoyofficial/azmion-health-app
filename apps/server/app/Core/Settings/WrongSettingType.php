<?php

declare(strict_types=1);

namespace App\Core\Settings;

use LogicException;

/** Code asked for a setting as a type it is not defined as (for example int() on a bool setting). */
final class WrongSettingType extends LogicException
{
    public static function for(string $key, SettingType $actual, string $asked): self
    {
        return new self("{$key} is a {$actual->value} setting, not {$asked}");
    }
}
