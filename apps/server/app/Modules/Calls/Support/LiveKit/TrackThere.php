<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

/** The sound or the picture a place sends now. Its id is new after every new connection of the browser. */
final readonly class TrackThere
{
    /** @param  'audio'|'video'  $kind */
    public function __construct(public string $sid, public string $kind, public bool $muted = false) {}
}
