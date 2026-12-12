<?php

declare(strict_types=1);

namespace App\Core\Notify;

use LogicException;

/** Which driver serves each channel. CoreServiceProvider binds the defaults; a later work package rebinds it. */
final class ChannelRegistry
{
    /** @param  array<string, Channel>  $drivers  keyed by NotifyChannel value */
    public function __construct(private readonly array $drivers) {}

    public function for(NotifyChannel $channel): Channel
    {
        return $this->drivers[$channel->value] ?? throw new LogicException("no driver bound for channel {$channel->value}");
    }
}
