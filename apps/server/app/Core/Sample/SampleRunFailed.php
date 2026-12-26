<?php

declare(strict_types=1);

namespace App\Core\Sample;

use App\Core\Logging\ErrorText;
use App\Core\Sample\Models\SampleDataRun;
use RuntimeException;
use Throwable;

/** A SampleData step threw: its rows were rolled back and the run is recorded as failed. */
final class SampleRunFailed extends RuntimeException
{
    public function __construct(public readonly SampleDataRun $run, Throwable $cause)
    {
        parent::__construct("Sample {$run->action->value} failed (run {$run->id}): ".ErrorText::message($cause), 0, $cause);
    }
}
