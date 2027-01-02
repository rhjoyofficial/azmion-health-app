<?php

declare(strict_types=1);

namespace App\Modules\Support\Messages;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;
use Illuminate\Support\Facades\DB;

/**
 * The circle `payer` (plan-WP-15 decision 8): money goes to the login that paid, nobody else, also not to the person's side.
 *
 * Money in the wallet is paid by nobody here: its owner hears of it. A new kind of thing in Payments\Support\MoneyNotices needs its line
 * below, or its notices lose their words and their link.
 *
 * It asks the tables and not the models of Payments, which are of that module alone. When Payments has a contract for "is this the
 * login that paid", that one takes the place of this query.
 */
final class LoginThatPaid implements MayStillHear
{
    /** Type => the table, and the column with the login whose money it is. */
    private const array TABLES = [
        'checkout' => ['checkouts', 'payer_user_id'],
        'patient_due' => ['patient_dues', 'payer_user_id'],
        'wallet_adjustment' => ['wallet_adjustments', 'user_id'],
        'wallet_payout' => ['wallet_payouts', 'user_id'],
    ];

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        return $about !== null && ($this->paidBy($userId, [$about->type => [$about->id]])[$about->type] ?? []) !== [];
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
        foreach (array_intersect_key(self::TABLES, $asked) as $type => [$table, $owner]) {
            $paid[$type] = array_values(DB::table($table)->whereIn('id', $asked[$type])->where($owner, $userId)->pluck('id')->map(strval(...))->all());
        }

        return $paid;
    }
}
