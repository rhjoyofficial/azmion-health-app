<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

/** Why a doctor cannot take a seat, with the times that stand in the way (only staff may read those). */
final readonly class SeatRefusal
{
    public const string ROLE_MISSING = 'role_missing';

    public const string SPECIALITY_MISSING = 'speciality_missing';

    public const string NOT_APPROVED = 'not_approved';

    public const string CREDENTIALS_END = 'credentials_end';

    public const string SHIFT_OVERLAP = 'shift_overlap';

    public const string SLOT_CLASH = 'slot_clash';

    /** @param  list<array{startsAt: string, endsAt: string, status: string}>  $times */
    public function __construct(
        public string $doctorId,
        public string $reason,
        public array $times = [],
    ) {}
}
