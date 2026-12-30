<?php

declare(strict_types=1);

namespace App\Modules\Booking\Defaults;

use App\Models\User;
use App\Modules\Booking\Contracts\VisitBrief;

/** Without the AI module there is no brief, and the page is whole without it. */
final class NoVisitBrief implements VisitBrief
{
    public function forDoctor(User $doctor, string $bookingId): ?array
    {
        return null;
    }
}
