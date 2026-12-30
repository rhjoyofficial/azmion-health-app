<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\SettlementRowFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a settlement file and how it matched (spec/02 settlement_rows, RT-28). A payment is matched by at
 * most one row (plan-WP-04 R5). In paisa, as the bank writes; the whole taka are filled from them by the database. A refund stands below zero.
 * journal_entry_id: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $import_id
 * @property string $tran_id
 * @property 'payment'|'refund' $kind
 * @property int $amount_paisa
 * @property int $fee_paisa
 * @property int $repeat_no which one of the equal lines of its file
 * @property int $amount_taka
 * @property int $fee_taka
 * @property CarbonImmutable|null $settled_on
 * @property string|null $payment_id
 * @property string|null $refund_id
 * @property string|null $wallet_payout_id
 * @property string|null $journal_entry_id
 * @property string $match_status
 * @property string|null $resolved_by
 * @property string|null $resolution_note
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(SettlementRowFactory::class)]
final class SettlementRow extends Model
{
    /** @use HasFactory<SettlementRowFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'settlement_rows';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_paisa' => 'integer',
            'repeat_no' => 'integer',
            'fee_paisa' => 'integer',
            'amount_taka' => 'integer',
            'fee_taka' => 'integer',
            'settled_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<SettlementImport, $this> */
    public function settlementImport(): BelongsTo
    {
        return $this->belongsTo(SettlementImport::class, 'import_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
