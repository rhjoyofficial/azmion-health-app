<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use RuntimeException;

/** The words of a signed version do not belong to its seal any more: nothing is printed and nothing is called genuine. The id only. */
final class BrokenSeal extends RuntimeException
{
    public function __construct(string $versionId)
    {
        parent::__construct("the seal of the prescription version {$versionId} does not hold");
    }
}
