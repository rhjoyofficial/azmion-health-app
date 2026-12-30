<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/** The days of one medicine, "2027-01-15". No last day: "when needed" without a number of days. */
final readonly class LineDays
{
    public function __construct(public ?string $begins, public ?string $last) {}
}
