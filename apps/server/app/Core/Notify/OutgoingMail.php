<?php

declare(strict_types=1);

namespace App\Core\Notify;

use Carbon\CarbonImmutable;

/** One mail on its way to the Outbox (plan-WP-15 decisions 1 and 20): to the address this login has when it leaves. */
final readonly class OutgoingMail
{
    public function __construct(
        public string $userId,
        public string $templateKey,
        public string $subject,
        public string $body,
        public Circle $circle = Circle::Login,
        public ?string $personId = null,
        public ?MessageAbout $about = null,
        public ?string $once = null,
        public ?CarbonImmutable $validUntil = null,
        public ?int $templateVersion = null,
        public ?string $notificationId = null,
        public ?CarbonImmutable $notificationAt = null,
    ) {}
}
