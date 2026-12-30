<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/** A pass of one booking to another doctor, as the money sees it (`booking_interventions`). */
final readonly class PassDeal
{
    /**
     * @param  int  $oldTaka  the fee of the booking before the pass
     * @param  int  $newTaka  the fee of the new doctor
     * @param  int  $platformFeeBp  our part of the new fee, as frozen for this pass
     * @param  bool  $isOffered  the patient may still say yes: they have not answered, the time is not over, the booking still stands and the new doctor is nobody of their side
     * @param  CarbonImmutable|null  $decideBy  until when; null: nobody is asked, the new doctor costs no more
     */
    public function __construct(
        public string $id,
        public string $bookingId,
        public string $personId,
        public string $newDoctorId,
        public int $oldTaka,
        public int $newTaka,
        public int $platformFeeBp,
        public bool $isOffered,
        public ?CarbonImmutable $decideBy,
    ) {}

    /** Positive: the new doctor costs more. */
    public function differenceTaka(): int
    {
        return $this->newTaka - $this->oldTaka;
    }
}
