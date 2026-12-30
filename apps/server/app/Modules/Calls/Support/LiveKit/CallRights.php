<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

/**
 * What one place in a room may do (plan-WP-16 decisions 5 and 8): nothing at first, send from "Start" on, hear from the gate on. In a
 * consult by sound the camera is never among the sources.
 */
final readonly class CallRights
{
    public function __construct(public bool $maySend, public bool $mayHear, public bool $withPicture) {}

    /** @return list<string> the words of the token; the server's own calls take them in capitals */
    public function sources(): array
    {
        return $this->withPicture ? ['camera', 'microphone'] : ['microphone'];
    }
}
