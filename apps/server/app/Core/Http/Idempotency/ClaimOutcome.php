<?php

declare(strict_types=1);

namespace App\Core\Http\Idempotency;

enum ClaimOutcome
{
    /** The key is ours now: run the handler. */
    case Run;

    /** Same key, same request, already answered: send the stored answer. */
    case Replay;

    /** Same key, same request, still running elsewhere. */
    case InProgress;

    /** Same key, different request (body, path or method). */
    case Reused;
}
