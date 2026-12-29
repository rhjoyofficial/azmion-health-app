<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Time\Clock;
use App\Modules\Calls\Models\Consult;

/** Another doctor takes the consult: whether the patient is new or known is a question about this doctor (plan-WP-19 decision 16). */
final class RelabelConsult
{
    public function __construct(private readonly Clock $clock) {}

    /** @param  'first'|'follow_up'  $label */
    public function handle(string $bookingId, string $label): void
    {
        Consult::query()->where('booking_id', $bookingId)->whereIn('status', ['pending_payment', 'waiting'])->update(['label' => $label, 'updated_at' => $this->clock->now()]);
    }
}
