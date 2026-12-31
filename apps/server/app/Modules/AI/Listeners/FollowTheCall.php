<?php

declare(strict_types=1);

namespace App\Modules\AI\Listeners;

use App\Modules\AI\Actions\StopForConsult;
use App\Modules\AI\Jobs\CountChangesJob;
use App\Modules\AI\Jobs\HearPieceJob;
use App\Modules\AI\Jobs\StopForConsultJob;
use App\Modules\AI\Jobs\WriteDraftsJob;
use App\Modules\Calls\Events\ConsentTakenBack;
use App\Modules\Calls\Events\RecordingFinished;
use App\Modules\Calls\Events\RecordingPieceSealed;
use App\Modules\Prescriptions\Events\ConsultClosed;

/** What happens in a call, for the AI (plan-WP-20 decisions 9, 14 and 15). A help never stands in the way of a call or of its recording. */
final class FollowTheCall
{
    public function __construct(private readonly StopForConsult $stop) {}

    public function piece(RecordingPieceSealed $event): void
    {
        if ($event->kind === 'audio') {
            rescue(fn () => HearPieceJob::dispatch($event->pieceId));
        }
    }

    public function finished(RecordingFinished $event): void
    {
        rescue(fn () => WriteDraftsJob::dispatch($event->consultId));
    }

    public function closed(ConsultClosed $event): void
    {
        rescue(fn () => CountChangesJob::dispatch($event->consultId));
    }

    /** Done at once, inside the request of the person. When that breaks it is done by a job: they never see an error for it. */
    public function takenBack(ConsentTakenBack $event): void
    {
        rescue(fn () => $this->stop->handle($event->consultId), fn () => StopForConsultJob::dispatch($event->consultId));
    }
}
