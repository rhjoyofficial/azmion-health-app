<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support\Words;

use RuntimeException;

/** The signed words name a format this program does not know, or are not words at all. Nothing is guessed: "Please open the paper". */
final class UnknownWordsFormat extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('These signed words cannot be read by this program.');
    }
}
