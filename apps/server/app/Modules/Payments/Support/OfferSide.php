<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/** Who made an offer about a doctor's fee; the other side answers it (plan-WP-11 decision 30). */
enum OfferSide: string
{
    case Doctor = 'doctor';
    case Admin = 'admin';
}
