<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The call is over and every piece of its recording has found its end (plan-WP-16, Interfaces). After the commit; once more when a piece
 * comes late and the word changes.
 */
final readonly class RecordingFinished
{
    use Dispatchable;

    /** @param  'ready'|'partial'|'failed'  $status */
    public function __construct(public string $consultId, public string $recordingId, public string $status) {}
}
