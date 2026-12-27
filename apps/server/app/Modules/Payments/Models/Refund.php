<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Payments\RefundFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money given back on a checkout (spec/02 refunds, FR-PAY-03, RT-02; plan-WP-04 decision 8, R1, R7). The database
 * refuses live refunds that pass the money paid, cash that passes its payment or comes from an unpaid payment, wallet
 * parts that pass the wallet used, the same automatic cause twice, any status move outside
 * requested -> approved -> initiated -> succeeded / failed / rejected, and changing amounts after 'requested'.
 * cause_ref is the thing an automatic rule refunds for (R7); journal_entry_id points at the Core ledger.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(RefundFactory::class)]
final class Refund extends Model
{
    /** @use HasFactory<RefundFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'refunds';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'cash_taka' => 'integer',
            'wallet_taka' => 'integer',
            'fraction_bp' => 'integer',
            'coupon_released_taka' => 'integer',
            'token_released_taka' => 'integer',
            'doctor_clawback_taka' => 'integer',
            'platform_part_taka' => 'integer',
            'from_payment_taka' => 'integer',
            'base_taka' => 'integer',
            'to_send_taka' => 'integer',
            'second_person_needed' => 'boolean',
            'checks' => 'integer',
            'next_check_at' => 'immutable_datetime',
            'rule_snapshot' => 'array',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Checkout, $this> */
    public function checkout(): BelongsTo
    {
        return $this->belongsTo(Checkout::class, 'checkout_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
