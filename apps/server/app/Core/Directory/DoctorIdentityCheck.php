<?php

declare(strict_types=1);

namespace App\Core\Directory;

use App\Models\User;

/**
 * Is this login the same person as this doctor (plan-WP-23 decision 15)? One person may hold a staff login and a doctor login, so
 * an equal user id is not enough. Whoever decides about a doctor's video, or reads the notes of its reports, is asked first.
 */
interface DoctorIdentityCheck
{
    public function isSelf(User $user, string $doctorId): bool;
}
