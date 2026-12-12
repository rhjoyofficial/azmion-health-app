<?php

declare(strict_types=1);

namespace App\Core\Notify;

use InvalidArgumentException;

/** A placeholder value must be text or a whole number; anything else (float, array, object, null) is refused. */
final class InvalidPlaceholderValue extends InvalidArgumentException
{
    public static function for(string $name, mixed $value): self
    {
        return new self("placeholder {$name} needs text or a whole number, got ".get_debug_type($value));
    }
}
