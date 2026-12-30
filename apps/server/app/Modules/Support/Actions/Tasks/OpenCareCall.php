<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Tasks;

use App\Core\Time\Clock;
use App\Modules\Support\Models\SupportTask;

/**
 * "Call this patient": the task that every emergency of a doctor leaves with the office (plan-WP-19 decision 19). It is written in the
 * transaction of the caller, and the intervention names it.
 *
 * Until WP-15b is joined it is a plain care call, due now. Then the body becomes OpenSupportTask::for(TaskKind::CareCall, the intervention
 * as its source, ..., OpenHours::nextStart()): due at once in the hours of the office, else when it opens.
 */
final class OpenCareCall
{
    public function __construct(private readonly Clock $clock) {}

    /** @return string the id of the task */
    public function handle(string $interventionId, string $personId, string $bookingId): string
    {
        $now = $this->clock->now();

        return SupportTask::query()->create([
            'kind' => 'care_call', 'person_id' => $personId, 'booking_id' => $bookingId, 'status' => 'open', 'due_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->id;
    }
}
