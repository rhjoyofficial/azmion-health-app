<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Tasks;

use App\Core\Notify\MessageAbout;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Support\OpenHours;

/**
 * "Call this patient": the task that every emergency of a doctor leaves with the office (plan-WP-19 decision 19). It is written in the
 * transaction of the caller, and the intervention names it. Due at once in the hours of the office, else when it opens.
 */
final class OpenCareCall
{
    public function __construct(private readonly OpenSupportTask $tasks, private readonly OpenHours $hours) {}

    /** @return string the id of the task */
    public function handle(string $interventionId, string $personId, string $bookingId): string
    {
        return $this->tasks->for(TaskKind::CareCall, new MessageAbout('intervention', $interventionId), $personId, $this->hours->nextStart(), bookingId: $bookingId);
    }
}
