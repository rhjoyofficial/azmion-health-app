<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Contracts;

/**
 * May this doctor treat a patient now (plan-WP-11, Interfaces with WP-13, WP-16, WP-17 and WP-19)? A suspended doctor
 * keeps the role DOC and its keys, so every doctor Action that treats a patient asks this and never a key alone.
 */
interface BookableCheck
{
    /** Approved, and the verified registration has not ended (its last day still counts). A hidden doctor may. */
    public function mayPractise(string $doctorId): bool;
}
