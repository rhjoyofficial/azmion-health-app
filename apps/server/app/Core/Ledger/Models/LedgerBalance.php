<?php

declare(strict_types=1);

namespace App\Core\Ledger\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cached balance of one account (spec/02 ledger_balances), signed, positive on the account's normal side.
 * Written only by LedgerPoster under a row lock; BalanceAudit recomputes it from the lines.
 *
 * @property string $account_id
 * @property int $balance
 * @property string $last_entry_id
 */
final class LedgerBalance extends Model
{
    public $incrementing = false;

    protected $table = 'ledger_balances';

    protected $primaryKey = 'account_id';

    protected $keyType = 'string';

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    protected function casts(): array
    {
        return [
            'balance' => 'integer',
        ];
    }
}
