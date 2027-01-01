<?php

declare(strict_types=1);

namespace App\Modules\Booking\Listeners;

use App\Modules\Booking\Actions\Assist\EndAssistSession;
use App\Modules\Prescriptions\Events\ConsultClosed;

/** The consult is over, so the health worker beside the patient has nothing more to do with it (plan-WP-24 decision 22). */
final readonly class EndHelpWithConsult
{
    public function __construct(private EndAssistSession $end) {}

    public function handle(ConsultClosed $event): void
    {
        $this->end->withConsult($event->consultId);
    }
}
