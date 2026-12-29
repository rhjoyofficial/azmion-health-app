<?php

declare(strict_types=1);

namespace App\Core\Notify\Contracts;

/**
 * The way to the phone app (plan-WP-15 decision 17). There is none before WP-30: a notice that asks for push then says `skipped`,
 * no row is written and no address is stored. WP-30 binds its own and adds what it needs to send.
 */
interface PushSender
{
    public function available(): bool;
}
