<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

use App\Models\User;

/**
 * Is this login the doctor of this consult now (plan-WP-12 decision 43)? For every module that lets the doctor write something that hangs
 * on a consult. The answer comes from the class behind ConsultAccessResolver, so there is one rule: approved, the doctor of the booking,
 * inside the days of `access.consult_window_days`, and after a pass only the new doctor, once the patient has agreed to them.
 *
 * It does not say that the doctor stands outside the patient's own side: whoever writes asks DoctorOfOwnSide too.
 */
interface ServesConsult
{
    /** An unknown consult and a value that is no id are a plain no. */
    public function serves(User $user, string $consultId): bool;
}
