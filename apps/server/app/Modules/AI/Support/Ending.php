<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

/** How a task ends without an answer: a state of `ai_jobs` and one word of ours. `$isFault`: the AI is to blame, so it counts to the stop. */
final readonly class Ending
{
    private function __construct(public string $status, public string $code, public bool $isFault = false) {}

    /** Somebody does not want it. */
    public static function switchedOff(string $code): self
    {
        return new self('switched_off', $code);
    }

    /** The AI cannot or may not answer at the moment. */
    public static function unavailable(string $code, bool $isFault = false): self
    {
        return new self('unavailable', $code, $isFault);
    }

    public static function failed(string $code, bool $isFault = false): self
    {
        return new self('failed', $code, $isFault);
    }
}
