<?php

declare(strict_types=1);

namespace App\Core\Directory;

/** Nobody sells "a doctor now". */
final class NoDoctorNow implements DoctorNow
{
    public function isOffered(): bool
    {
        return false;
    }
}
