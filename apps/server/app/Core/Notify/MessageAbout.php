<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** What a message is about ("booking", its id), so that "is it still true?" can be asked when it leaves (plan-WP-15 decision 13). */
final readonly class MessageAbout
{
    public function __construct(
        public string $type,
        public string $id,
    ) {}
}
