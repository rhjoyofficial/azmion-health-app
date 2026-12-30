<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

/** What a doctor, or the office for them, asks when they cannot come (plan-WP-19 decision 12). Everything in it is asked again on the server. */
final readonly class DoctorOutOrder
{
    public const string CANCEL = 'cancel';

    public const string PASS = 'pass';

    public const string RESCHEDULE = 'reschedule';

    private function __construct(
        public string $action,
        #[\SensitiveParameter] public string $reason,
        /** The key of this tap: a second one with the same key gets the same answer. */
        public string $onceKey,
        /** The version of the booking the page held. */
        public string $version,
        /** pass: a time of another doctor; reschedule: another free time of the own doctor. */
        public ?string $slotId = null,
        /** pass: the price of the other doctor as the page showed it. */
        public ?int $feeShownTaka = null,
    ) {}

    public static function cancel(string $reason, string $onceKey, string $version): self
    {
        return new self(self::CANCEL, $reason, $onceKey, $version);
    }

    public static function pass(string $slotId, int $feeShownTaka, string $reason, string $onceKey, string $version): self
    {
        return new self(self::PASS, $reason, $onceKey, $version, strtolower($slotId), $feeShownTaka);
    }

    public static function reschedule(string $slotId, string $reason, string $onceKey, string $version): self
    {
        return new self(self::RESCHEDULE, $reason, $onceKey, $version, strtolower($slotId));
    }
}
