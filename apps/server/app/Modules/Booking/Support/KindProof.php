<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\BookingKind;
use InvalidArgumentException;

/**
 * Why this person may buy a kind that is not on sale to everybody (plan-WP-12 decision 19): the consult a follow-up belongs
 * to, the alert, the referral. An Action of the package that owns the right makes it, after it has checked that right. No
 * controller makes one and nothing of it comes from a request.
 */
final readonly class KindProof
{
    private function __construct(public BookingKind $kind, public ?string $parentConsultId = null, public ?string $criticalAlertId = null) {}

    /** The right to a follow-up of a closed consult (WP-17). A report after a consult is sent free and is no booking (WP-17 decision 39). */
    public static function afterConsult(BookingKind $kind, string $consultId): self
    {
        if ($kind !== BookingKind::FollowUp) {
            throw new InvalidArgumentException("{$kind->value} does not follow a consult");
        }

        return new self($kind, parentConsultId: $consultId);
    }

    /** The follow-up of a critical alert (WP-19). */
    public static function afterAlert(string $alertId): self
    {
        return new self(BookingKind::AlertFollowup, criticalAlertId: $alertId);
    }

    /** The person said yes to a referral (12c). */
    public static function referral(string $fromConsultId): self
    {
        return new self(BookingKind::Referral, parentConsultId: $fromConsultId);
    }
}
