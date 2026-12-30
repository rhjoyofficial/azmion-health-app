<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use RuntimeException;

/** One field of a line that cannot stand: its name on the page, and the word of `rx_errors` that says why. */
final class DoseFieldProblem extends RuntimeException
{
    public function __construct(public readonly string $field, public readonly string $why)
    {
        parent::__construct("{$field}: {$why}");
    }
}
