<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use InvalidArgumentException;
use SensitiveParameter;

/** What the doctor asks for after a consult: a doctor or a speciality, never both. The form of DC-28 (WP-19) and the app build one. */
final readonly class ReferralWish
{
    public const int REASON_MIN = 10;

    public const int REASON_MAX = 2_000;

    /** @param  'referral'|'second_opinion'  $kind */
    public function __construct(
        public string $consultId,
        public string $kind,
        public ?string $toDoctorId,
        public ?string $toSpecialityId,
        #[SensitiveParameter] public string $reason,
    ) {
        $length = mb_strlen($reason);
        if (($toDoctorId === null) === ($toSpecialityId === null) || $length < self::REASON_MIN || $length > self::REASON_MAX) {
            throw new InvalidArgumentException('a referral names one doctor or one speciality, and says why');
        }
    }
}
