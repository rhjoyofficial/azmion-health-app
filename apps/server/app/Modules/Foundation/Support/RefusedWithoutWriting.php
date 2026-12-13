<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use RuntimeException;

/**
 * Internal to SecondStepLock::run(): rolls the check's transaction back when it refuses before writing anything,
 * then run() returns the problem. Never leaves run().
 */
final class RefusedWithoutWriting extends RuntimeException
{
    public function __construct(public readonly AuthProblem $problem)
    {
        parent::__construct($problem->problem);
    }
}
