<?php

declare(strict_types=1);

namespace App\Core\Ledger\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A posted journal line (spec/02 journal_lines). APPEND-ONLY. Not to be confused with
 * App\Core\Ledger\JournalLine, the line you hand to LedgerPoster.
 *
 * @property string $id
 * @property string $entry_id
 * @property string $account_id
 * @property int $debit_amount
 * @property int $credit_amount
 * @property CarbonImmutable $occurred_at the time of its entry (plan-WP-13, 013000)
 */
final class JournalLine extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'journal_lines';

    /** @return BelongsTo<JournalEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    protected function casts(): array
    {
        return [
            'debit_amount' => 'integer',
            'credit_amount' => 'integer',
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
