<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use RuntimeException;

/** The call server did not answer, or not with what we asked for. Nobody knows what it holds now: nothing may be concluded from it. */
final class CallServerAway extends RuntimeException
{
    /** @param  string  $word  the word the server refused with; empty: there was no answer, so what we asked for may have happened */
    public function __construct(string $message = '', public readonly string $word = '')
    {
        parent::__construct($message);
    }

    /** Every recorder has as much to do as it can take. */
    public function isFull(): bool
    {
        return $this->word === 'resource_exhausted';
    }
}
