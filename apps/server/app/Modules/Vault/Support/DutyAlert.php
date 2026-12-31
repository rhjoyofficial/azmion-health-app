<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Accounts\Support\DutyFacts;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\CriticalValueRule;

/** One alert before the doctor who opened it, with what they may do about it now. */
final readonly class DutyAlert
{
    /**
     * @param  ShownValue|null  $latest  the last value that joined it while it waited; null: none did
     * @param  DutyFacts|null  $person  null: erased since
     * @param  int|null  $age  in full years on the day of the measurement
     * @param  array<string, string>  $doctors  names by doctor id: who took it, who has it now
     * @param  array<string, string>  $writers  names by login: who wrote the outcomes
     */
    public function __construct(
        public CriticalAlert $alert,
        public ShownValue $value,
        public ?ShownValue $latest,
        public CriticalValueRule $rule,
        public ?DutyFacts $person,
        public ?int $age,
        public array $doctors,
        public array $writers,
        public bool $isMine,
        public bool $mayTake,
        public bool $mayTakeOver,
        public bool $mayWriteOutcome,
        /** The doctor who has it, while they are on duty (CallAfterAlert). */
        public bool $mayCall,
    ) {}
}
