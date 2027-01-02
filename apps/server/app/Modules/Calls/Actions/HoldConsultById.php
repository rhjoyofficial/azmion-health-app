<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Holds a consult until the end of the transaction, first of all rows (lock order of plan-WP-20: consult, job, draft, items, usage). It
 * writes the row to itself and does not only lock it: at REPEATABLE READ a second transaction would else go on with the picture it had
 * before it waited; now PostgreSQL refuses it and the transaction is run again.
 */
final class HoldConsultById
{
    public function handle(string $consultId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a consult is held only inside a transaction');
        }
        Consult::query()->toBase()->where('id', $consultId)->update(['updated_at' => DB::raw('updated_at')]);
    }
}
