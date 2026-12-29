<?php

declare(strict_types=1);

namespace App\Core\Notify;

use Carbon\CarbonImmutable;

/** One mail on its way to the Outbox (plan-WP-15 decisions 1 and 20): to the address this login has when it leaves. */
final readonly class OutgoingMail
{
    public Circle $circle;

    /**
     * @param  Circle|null  $circle  who is asked again when it leaves; may only be left out when no person is named
     */
    public function __construct(
        public string $userId,
        public string $templateKey,
        public string $subject,
        public string $body,
        ?Circle $circle = null,
        public ?string $personId = null,
        public ?MessageAbout $about = null,
        public ?string $once = null,
        public ?CarbonImmutable $validUntil = null,
        public ?int $templateVersion = null,
        public ?string $notificationId = null,
        public ?CarbonImmutable $notificationAt = null,
    ) {
        $this->circle = Circle::checked($circle, $personId, $about);
    }
}
