<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** Which copy of a recording is watched (`recording_replays.kind`). "Sound" never held a picture: it is another file, not a hidden one. */
enum CopyKind: string
{
    case Full = 'full';
    case Sound = 'sound';
}
