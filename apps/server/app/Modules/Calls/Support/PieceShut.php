<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use RuntimeException;

/** A piece of a recording may not be opened for this purpose now. $why is one word for the log and the caller, never a name. */
final class PieceShut extends RuntimeException
{
    /** @param  'gone'|'consent_withdrawn'|'ai_off'|'doctor_consent'|'no_review'  $why */
    public function __construct(public readonly string $why)
    {
        parent::__construct("this piece of a recording stays shut: {$why}");
    }
}
