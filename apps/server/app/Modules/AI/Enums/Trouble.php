<?php

declare(strict_types=1);

namespace App\Modules\AI\Enums;

/** Why a call to the AI service gave no answer. What follows from each stands in RunTask. */
enum Trouble: string
{
    /** Nobody there, too slow, or broken inside. */
    case Away = 'away';

    /** Full at the moment. */
    case Busy = 'busy';

    /** The signature is too old, or the service has just started: sign anew and try again. Never the end of a task. */
    case SignAgain = 'sign_again';

    /** It does not know the task, or no longer has its sound: it was started anew. */
    case Unknown = 'unknown';

    /** The task was deleted there and is not taken again. */
    case Forgotten = 'forgotten';

    /** The same task is there with other content. */
    case OtherContent = 'other_content';

    /** It does not take the task as it is: a fault of ours. */
    case Refused = 'refused';

    /** The answer is not signed as it must be, or has another form than agreed. Nothing of it is believed. */
    case NotBelieved = 'not_believed';
}
