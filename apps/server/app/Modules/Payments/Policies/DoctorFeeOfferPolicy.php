<?php

declare(strict_types=1);

namespace App\Modules\Payments\Policies;

use App\Core\Auth\BasePolicy;

/**
 * The fee offers between a doctor and the admin side (plan-WP-11 decision 30), the Policy of DoctorFeeOffer. Group C
 * writes `viewOwn`, `propose`, `answer` and `withdraw` here; an ability that is not written is refused.
 */
final class DoctorFeeOfferPolicy extends BasePolicy {}
