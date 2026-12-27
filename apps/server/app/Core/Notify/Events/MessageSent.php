<?php

declare(strict_types=1);

namespace App\Core\Notify\Events;

use App\Core\Notify\MessageAbout;
use Carbon\CarbonImmutable;

/** A service took the message (plan-WP-15 "Interfaces"). Told after the row was written; no number and no text in it. */
final readonly class MessageSent
{
    public function __construct(
        public string $messageId,
        public string $templateKey,
        public ?MessageAbout $about,
        public CarbonImmutable $at,
    ) {}
}
