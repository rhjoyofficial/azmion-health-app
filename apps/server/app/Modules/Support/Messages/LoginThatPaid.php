<?php

declare(strict_types=1);

namespace App\Modules\Support\Messages;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;
use Illuminate\Support\Facades\DB;

/**
 * The circle `payer` (plan-WP-15 decision 8): money goes to the login that paid, nobody else, also not to the person's side.
 *
 * It asks the tables and not the models of Payments, which are of that module alone. When Payments has a contract for "is this the
 * login that paid", that one takes the place of this query.
 */
final class LoginThatPaid implements MayStillHear
{
    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $table = match ($about?->type) {
            'checkout' => 'checkouts',
            'patient_due' => 'patient_dues',
            default => null,
        };

        return $table !== null && DB::table($table)->where('id', $about->id)->where('payer_user_id', $userId)->exists();
    }
}
