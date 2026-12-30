<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** Why somebody could not come in (`call_participants.tried_reason`). `NoService` is written by our server, the others come from the page. */
enum TriedReason: string
{
    case NoMicrophone = 'no_microphone';
    case NoCamera = 'no_camera';
    case NoNetwork = 'no_network';
    case NoBrowser = 'no_browser';
    case NoService = 'no_service';
    case Other = 'other';

    /** What a page may say; the other one is ours. */
    public const array BROWSER = ['no_microphone', 'no_camera', 'no_network', 'no_browser', 'other'];
}
