<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Payments\SettlementRowFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a settlement file and how it matched (spec/02 settlement_rows, RT-28). A payment is matched by at
 * most one row (plan-WP-04 R5). journal_entry_id: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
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
