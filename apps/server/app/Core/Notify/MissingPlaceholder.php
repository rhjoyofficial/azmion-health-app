<?php

declare(strict_types=1);

namespace App\Core\Notify;

use InvalidArgumentException;

/** The template asks for a value the caller did not give. Nothing is written or sent. */
final class MissingPlaceholder extends InvalidArgumentException
{
    /** @param  list<string>  $names */
    public static function for(array $names): self
    {
        return new self('missing value for placeholder: '.implode(', ', $names));
    }
}
