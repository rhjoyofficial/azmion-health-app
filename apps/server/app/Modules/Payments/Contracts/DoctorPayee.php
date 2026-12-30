<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

final readonly class DoctorPayee
{
    /**
     * @param  PayoutAccount|null  $account  null: the doctor has not written one yet
     * @param  bool  $hasLeft  works here no more and cannot ask for money: finance starts the last payout
     * @param  list<string>  $recoveredBy  the staff logins that changed the number of this login or reset its second step: they do not let the payouts go on
     * @param  CarbonImmutable|null  $phoneMovedAt  when the office last changed the number of this login
     */
    public function __construct(
        public string $doctorId,
        public string $userId,
        public string $name,
        public ?PayoutAccount $account,
        public ?CarbonImmutable $accountChangedAt,
        public bool $hasLeft = false,
        public array $recoveredBy = [],
        public ?CarbonImmutable $phoneMovedAt = null,
    ) {}
}
