<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use InvalidArgumentException;

/**
 * What one price is for: a speciality, a kind of consult and a mode, for one doctor or for all of them (null). There is at
 * most one price in force and one waiting price per key (plan-WP-11 decision 26).
 */
final readonly class FeeKey
{
    /** @var list<string> the values of `fee_schedules.booking_kind`; a referral or an alert follow-up has no price of its own */
    public const array KINDS = ['scheduled', 'instant', 'follow_up', 'report_followup'];

    /** @var list<string> */
    public const array MODES = ['video', 'audio'];

    public function __construct(
        public string $specialityId,
        public string $bookingKind,
        public string $mode,
        public ?string $doctorId = null,
    ) {
        if (! in_array($bookingKind, self::KINDS, true) || ! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException("no price is kept for {$bookingKind} by {$mode}");
        }
    }
}
