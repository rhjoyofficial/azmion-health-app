<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Payments\PayoutItemFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment inside a payout run (spec/02 payout_items). It pays exactly its request's doctor and amount
 * (composite FK), is created only for an approved request in a draft run, and is paid only once its run is approved
 * (plan-WP-04 R2). doctor_id and journal_entry_id: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PayoutItemFactory::class)]
final class PayoutItem extends Model
{
    /** @use HasFactory<PayoutItemFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'payout_items';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PayoutRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayoutRun::class, 'payout_run_id');
    }

    /** @return BelongsTo<WithdrawalRequest, $this> */
    public function withdrawalRequest(): BelongsTo
    {
        return $this->belongsTo(WithdrawalRequest::class, 'withdrawal_request_id');
    }
}
