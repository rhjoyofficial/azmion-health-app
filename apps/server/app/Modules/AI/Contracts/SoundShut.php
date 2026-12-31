<?php

declare(strict_types=1);

namespace App\Modules\AI\Contracts;

use App\Modules\AI\Support\Ending;
use RuntimeException;

/** The sound of a task may not be opened, or not be sent: the task ends as it says, and nobody tries again. Thrown by AiInputs::$sound. */
final class SoundShut extends RuntimeException
{
    public function __construct(public readonly Ending $ending)
    {
        parent::__construct("the sound stays shut: {$ending->code}");
    }
}
