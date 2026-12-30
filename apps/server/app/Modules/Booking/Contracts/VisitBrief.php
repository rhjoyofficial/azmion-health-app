<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

use App\Models\User;

/** What the AI wrote for the doctor of this booking (plan-WP-20 decisions 11 to 13). The AI module binds its own. */
interface VisitBrief
{
    /**
     * Asked after ShowDoctorBooking has let this doctor in. It never waits for the AI. When it breaks, the page opens without it.
     *
     * @return array<string, mixed>|null VisitAi (booking-pages.d.ts); null: this login does not see the work of the AI
     */
    public function forDoctor(User $doctor, string $bookingId): ?array;
}
