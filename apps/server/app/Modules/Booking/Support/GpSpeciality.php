<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use Illuminate\Support\Facades\DB;

/** The speciality an instant consult is sold for (plan-WP-12 decision 36): the first active one that is general practice. */
final class GpSpeciality
{
    public static function id(): ?string
    {
        return DB::table('specialities')->where('is_active', true)->where('is_gp', true)->orderBy('sort')->orderBy('id')->value('id');
    }
}
