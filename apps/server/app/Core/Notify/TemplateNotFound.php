<?php

declare(strict_types=1);

namespace App\Core\Notify;

use RuntimeException;

/** No published template for this key and channel, in the asked language or the other one. */
final class TemplateNotFound extends RuntimeException
{
    public static function for(string $key, NotifyChannel $channel, string $locale): self
    {
        return new self("no published template {$key} for {$channel->value} in {$locale} or the other language");
    }
}
