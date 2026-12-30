<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Time\Clock;
use App\Modules\Calls\Models\Consult;

/**
 * The consult of "practice: end" (plan-WP-12 decision 39): begun and ended in one moment, until WP-16 has a call that does both. It is
 * not closed: that takes the checklist and the paper of the doctor. A consult nobody agreed to never begins, so it stays as it is.
 */
final class EndPracticeConsult
{
    public function __construct(private readonly Clock $clock) {}

    public function handle(string $bookingId): void
    {
        $now = $this->clock->now();
        $begun = Consult::query()->where('booking_id', $bookingId)->where('status', 'waiting')->whereNotNull('consent_record_id')
            ->update(['status' => 'in_progress', 'started_at' => $now, 'updated_at' => $now]);
        if ($begun === 1) {
            Consult::query()->where('booking_id', $bookingId)->where('status', 'in_progress')->update(['status' => 'ended', 'ended_at' => $now, 'updated_at' => $now]);
        }
    }
}
