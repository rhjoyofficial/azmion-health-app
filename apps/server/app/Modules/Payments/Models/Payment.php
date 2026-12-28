<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One gateway payment of a checkout (spec/02 payments, FR-PAY-01, 09). Wallet money and free checkouts never make
 * a payments row (RT-45). Once paid, amount and late_after_hold are frozen and the status only moves towards refunded.
 * journal_entry_id points at the Core ledger: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $checkout_id
 * @property int $amount_taka
 * @property string $currency
 * @property string $gateway
 * @property string|null $method
 * @property bool $late_after_hold
 * @property string $tran_id
 * @property string|null $gateway_val_id
 * @property string|null $gateway_bank_tran_id
 * @property string|null $card_brand
 * @property string $status
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $validated_at
 * @property int|null $gateway_fee_taka
 * @property string|null $journal_entry_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property string|null $hold_reason
 * @property int|null $confirmed_paisa
 * @property string|null $session_key
 * @property string|null $page_address_enc
 * @property string|null $unused_reason
 * @property string|null $unused_entry_id
 * @property CarbonImmutable|null $next_check_at
 * @property int $checks
 * @property CarbonImmutable|null $compared_at
 * @property string|null $hold_note
 */
#[UseFactory(PaymentFactory::class)]
final class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'payments';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'gateway_fee_taka' => 'integer',
            'late_after_hold' => 'boolean',
            'confirmed_paisa' => 'integer',
            'page_address_enc' => 'encrypted',
            'checks' => 'integer',
            'next_check_at' => 'immutable_datetime',
            'compared_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'validated_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Checkout, $this> */
    public function checkout(): BelongsTo
    {
        return $this->belongsTo(Checkout::class, 'checkout_id');
    }

    /** @return HasMany<PaymentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class, 'payment_id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'payment_id');
    }
}
