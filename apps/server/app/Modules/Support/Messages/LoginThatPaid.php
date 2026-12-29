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
    /** What can be paid: type => table. */
    private const array TABLES = ['checkout' => 'checkouts', 'patient_due' => 'patient_dues'];

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $table = self::TABLES[$about->type ?? ''] ?? null;

        return $about !== null && $table !== null && DB::table($table)->where('id', $about->id)->where('payer_user_id', $userId)->exists();
    }

    /**
     * The same question about many things, for a page of notices: one statement for each kind.
     *
     * @param  array<string, list<string>>  $asked  type => ids
     * @return array<string, list<string>> type => ids of those that this login paid
     */
    public function paidBy(string $userId, array $asked): array
    {
        $paid = [];
        foreach (array_intersect_key(self::TABLES, $asked) as $type => $table) {
            $paid[$type] = array_values(DB::table($table)->whereIn('id', $asked[$type])->where('payer_user_id', $userId)->pluck('id')->map(strval(...))->all());
        }

        return $paid;
    }
}
