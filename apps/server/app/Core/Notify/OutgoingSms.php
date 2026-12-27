<?php

declare(strict_types=1);

namespace App\Core\Notify;

use Carbon\CarbonImmutable;

/** One SMS on its way to the Outbox (plan-WP-15 decision 1). Pot and circle come from NoticeRules unless they are named. */
final readonly class OutgoingSms
{
    private function __construct(
        public string $templateKey,
        public string $body,
        public ?Pot $pot,
        public ?Circle $circle,
        public ?string $userId,
        public ?string $number,
        public ?string $personId,
        public ?MessageAbout $about,
        public ?string $once,
        public ?CarbonImmutable $validUntil,
        public ?CarbonImmutable $notBefore,
        public bool $mustArrive,
        public ?int $templateVersion,
        public ?string $notificationId,
        public ?CarbonImmutable $notificationAt,
    ) {}

    /** To the number this login has when the message leaves. */
    public static function toLogin(
        string $userId,
        string $templateKey,
        string $body,
        ?Pot $pot = null,
        ?Circle $circle = null,
        ?string $personId = null,
        ?MessageAbout $about = null,
        ?string $once = null,
        ?CarbonImmutable $validUntil = null,
        ?CarbonImmutable $notBefore = null,
        bool $mustArrive = false,
        ?int $templateVersion = null,
        ?string $notificationId = null,
        ?CarbonImmutable $notificationAt = null,
    ): self {
        return new self($templateKey, $body, $pot, $circle, $userId, null, $personId, $about, $once, $validUntil, $notBefore, $mustArrive, $templateVersion, $notificationId, $notificationAt);
    }

    /**
     * To exactly this number (E.164), whoever has it: the old one, an invited one, the one of an erased login.
     *
     * @param  string|null  $userId  the login it concerns, if there is one: switched off and limits are asked for it
     */
    public static function toNumber(
        string $number,
        string $templateKey,
        string $body,
        ?Pot $pot = null,
        ?string $userId = null,
        ?string $personId = null,
        ?MessageAbout $about = null,
        ?string $once = null,
        ?CarbonImmutable $validUntil = null,
        ?int $templateVersion = null,
    ): self {
        return new self($templateKey, $body, $pot, Circle::Number, $userId, $number, $personId, $about, $once, $validUntil, null, false, $templateVersion, null, null);
    }
}
