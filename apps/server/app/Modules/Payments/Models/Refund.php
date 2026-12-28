<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Payments\Enums\RefundStatus;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\RefundFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Money given back on a checkout (spec/02 refunds, FR-PAY-03, RT-02; plan-WP-04 decision 8, R1, R7). The database
 * refuses live refunds that pass the money paid, cash that passes its payment or comes from an unpaid payment, wallet
 * parts that pass the wallet used, the same automatic cause twice, any status move outside
 * requested -> approved -> initiated -> succeeded / failed / rejected, and changing amounts after 'requested'.
 * cause_ref is the thing an automatic rule refunds for (R7); journal_entry_id points at the Core ledger.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $checkout_id
 * @property string|null $payment_id
 * @property int $amount_taka
 * @property int $cash_taka
 * @property int $wallet_taka
 * @property int $fraction_bp
 * @property int $coupon_released_taka
 * @property int $token_released_taka
 * @property int $doctor_clawback_taka
 * @property int $platform_part_taka
 * @property string|null $clawback_account
 * @property string $destination
 * @property string $reason_code
 * @property string|null $cause_ref
 * @property array<string, mixed> $rule_snapshot
 * @property string $status
 * @property string|null $requested_by
 * @property string|null $approved_by
 * @property string|null $gateway_refund_ref
 * @property string|null $journal_entry_id
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property string|null $gateway_refund_no
 * @property string|null $retry_of_id
 * @property string|null $debt_entry_id
 * @property string|null $booking_id
 * @property int $from_payment_taka
 * @property int $base_taka
 * @property int $to_send_taka
 * @property bool $second_person_needed
 * @property CarbonImmutable|null $next_check_at
 * @property int $checks
 */
#[UseFactory(RefundFactory::class)]
final class Refund extends Model
{
    /** @use HasFactory<RefundFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'refunds';

    protected $guarded = [];

    /**
     * The last try of each refund, without a "no": where the money is now. What of these did not succeed is owed to the patient.
     *
     * @return Builder<self>
     */
    public static function lastTries(): Builder
    {
        return self::query()->where('refunds.status', '!=', RefundStatus::Rejected->value)
            ->whereNotExists(static fn (QueryBuilder $next) => $next->from('refunds as next_try')->whereColumn('next_try.retry_of_id', 'refunds.id'));
    }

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
