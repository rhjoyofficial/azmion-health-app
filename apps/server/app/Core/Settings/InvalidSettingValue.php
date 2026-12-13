<?php

declare(strict_types=1);

namespace App\Core\Settings;

use DomainException;

/** A setting change the admin can fix: wrong type, out of range, scope not allowed, a cross-setting rule, no reason. */
final class InvalidSettingValue extends DomainException
{
    public static function because(string $key, string $problem): self
    {
        return new self("{$key} {$problem}");
    }
}
