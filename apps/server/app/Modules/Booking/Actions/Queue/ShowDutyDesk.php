<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Models\User;
use LogicException;

/** The page of the duty doctor: the switch, how many wait, the own offer, the own patient. Never another patient. */
final class ShowDutyDesk
{
    /** @return array<string, mixed> DutyDeskPage */
    public function handle(User $user): array
    {
        throw new LogicException('WP-12b group G builds this');
    }
}
