<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Policies;

use App\Core\Auth\BasePolicy;

/**
 * Leave, breaks, extra hours and blocked times of one doctor (plan-WP-11 decisions 35 and 39), the Policy of
 * ScheduleException. Group D writes the abilities here; an ability that is not written is refused.
 */
final class SchedulePolicy extends BasePolicy {}
