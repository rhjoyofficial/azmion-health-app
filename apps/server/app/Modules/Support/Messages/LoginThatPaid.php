<?php

declare(strict_types=1);

namespace App\Modules\Support\Messages;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;

/** The circle `payer` (plan-WP-15 decision 8): money goes to the login that paid, nobody else, also not to the person's side. */
final class LoginThatPaid implements MayStillHear
{
    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $paid = match ($about?->type) {
            'checkout' => Checkout::query(),
            'patient_due' => PatientDue::query(),
            default => null,
        };

        return $paid !== null && $paid->whereKey($about->id)->where('payer_user_id', $userId)->exists();
    }
}
