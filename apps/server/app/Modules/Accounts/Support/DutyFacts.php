<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Carbon\CarbonImmutable;

/** What a duty doctor with an open critical alert needs to reach a person (PersonFacts::forDuty), and no more. */
final readonly class DutyFacts
{
    /**
     * @param  string|null  $phone  the number of the person's own login; null for a dependant
     * @param  string|null  $loginId  the id of the person's own login; null for a dependant
     */
    public function __construct(
        public string $name,
        public ?CarbonImmutable $birthDate,
        public ?string $sex,
        public ?string $phone,
        public ?string $loginId,
    ) {}
}
