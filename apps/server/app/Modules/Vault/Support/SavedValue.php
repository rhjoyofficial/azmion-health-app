<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;

/** What became of a typed value: the row, with the answer of the danger check, and the alert it raised or joined. */
final readonly class SavedValue
{
    public function __construct(public Observation $value, public ?CriticalAlert $alert) {}
}
