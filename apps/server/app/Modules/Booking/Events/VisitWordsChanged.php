<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The form before a consult or the recording was saved, changed or taken away. Sent after the commit. It names the booking and nothing of what was said; who listens (WP-20: the brief for the doctor) reads the rest again. */
final readonly class VisitWordsChanged
{
    use Dispatchable;

    public function __construct(public string $bookingId) {}
}
