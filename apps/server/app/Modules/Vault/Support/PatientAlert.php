<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\CriticalValueRule;

/** An alert as the patient's side reads it (plan-WP-18 decision 36 c). */
final readonly class PatientAlert
{
    public function __construct(public CriticalAlert $alert, public ShownValue $value, public CriticalValueRule $rule, public ?string $upazilaId) {}

    /** A doctor has finished it. */
    public function isAnswered(): bool
    {
        return ! AlertOutcome::isOpen($this->alert);
    }
}
