<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

final readonly class DoctorPayee
{
    /**
     * @param  PayoutAccount|null  $account  null: the doctor has not written one yet
     * @param  list<string>  $recoveredBy  the staff logins that changed the number of this login or reset its second step: they do not let the payouts go on
     */
    public function __construct(
        public string $doctorId,
        public string $userId,
        public string $name,
        public ?PayoutAccount $account,
        public ?CarbonImmutable $accountChangedAt,
        public array $recoveredBy = [],
    ) {}
}
