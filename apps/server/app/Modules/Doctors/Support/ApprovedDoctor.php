<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use Illuminate\Database\Query\Builder;

/**
 * The doctor behind a login, while approved: the one rule for every read of a patient's papers as a doctor (plan-WP-12 decision 6,
 * plan-WP-18 decision 42). A right and a share outlive a suspension, so whoever opens such a paper asks here, at every read: a
 * doctor who is suspended, has left or was erased sees nothing on the next request.
 *
 * The end of a registration does not count here: that doctor sells and starts nothing any more (BookableCheck::mayPractise), but
 * still reads what was theirs, for as long as the paper itself is open to them.
 */
final class ApprovedDoctor
{
    /** Their `doctors` row as a sub-query of ids, for a list: none for a guest and for whoever is not approved. */
    public static function ids(?User $user): Builder
    {
        return DoctorRows::ownIds($user)->where('status', DoctorStatus::Approved->value);
    }

    public static function idOf(?User $user): ?string
    {
        $id = self::ids($user)->value('id');

        return is_string($id) ? $id : null;
    }
}
