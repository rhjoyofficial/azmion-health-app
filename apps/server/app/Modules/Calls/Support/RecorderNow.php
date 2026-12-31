<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

/** What one look at the recorder found: is this call recorded at all, and does every voice in the room run into a file? */
final readonly class RecorderNow
{
    public function __construct(public bool $isWished, public bool $soundRuns) {}
}
