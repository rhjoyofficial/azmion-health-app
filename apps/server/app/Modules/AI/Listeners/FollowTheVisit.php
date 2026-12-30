<?php

declare(strict_types=1);

namespace App\Modules\AI\Listeners;

use App\Modules\Accounts\Events\AiListeningChanged;
use App\Modules\AI\Actions\StopForPerson;
use App\Modules\AI\Jobs\PrepareVisitJob;
use App\Modules\AI\Jobs\StopForPersonJob;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Events\BookingConfirmed;
use App\Modules\Booking\Events\BookingMoved;
use App\Modules\Booking\Events\VisitWordsChanged;

/** What happens to a visit, for the AI (plan-WP-20 decisions 9, 11 and 12). */
final class FollowTheVisit
{
    public function __construct(private readonly StopForPerson $stop) {}

    public function visit(BookingConfirmed|BookingMoved|BookingCancelled|VisitWordsChanged $event): void
    {
        // A help never stands in the way of a booking. DueBriefsJob finds the visit again.
        rescue(fn () => PrepareVisitJob::dispatch($event->bookingId));
    }

    /** A no is done at once, inside the request of the person. When that breaks it is done by a job: they never see an error for it. */
    public function listening(AiListeningChanged $event): void
    {
        if (! $event->allowed) {
            rescue(fn () => $this->stop->handle($event->personId), fn () => StopForPersonJob::dispatch($event->personId));
        }
    }
}
