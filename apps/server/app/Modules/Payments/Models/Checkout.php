<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\CheckoutFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One priced basket for anything a patient pays (spec/02 checkouts, FR-PAY-01, 02, 08, 11, 12). The database checks
 * the total, the token arithmetic, the paid amount and, at commit, that a settled checkout's payments and dues add up
 * (plan-WP-04 R6); once paid, the basket and the money paid are frozen; money paid never drops below live refunds (R1).
 * person_id points at Accounts; purpose_id is polymorphic; loyalty_tier_id points at a WP-05 table: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $person_id
 * @property string $payer_user_id
 * @property string $purpose_type
 * @property string $purpose_id
 * @property int $subtotal_taka
 * @property int $perk_discount_taka
 * @property int $coupon_discount_taka
 * @property int $token_discount_taka
 * @property int $wallet_used_taka
 * @property int $entitlement_discount_taka
 * @property int $loyalty_discount_taka
 * @property int $dues_added_taka
 * @property int $tokens_spent
 * @property int|null $tokens_per_taka_snapshot
 * @property string|null $loyalty_tier_id
 * @property int $total_taka
 * @property string $money_model
 * @property string $discount_borne_by
 * @property int $money_paid_taka
 * @property int $refunded_taka
 * @property string $status
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CheckoutFactory::class)]
final class Checkout extends Model
{
    /** @use HasFactory<CheckoutFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'checkouts';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'subtotal_taka' => 'integer',
            'perk_discount_taka' => 'integer',
            'coupon_discount_taka' => 'integer',
            'token_discount_taka' => 'integer',
            'wallet_used_taka' => 'integer',
            'entitlement_discount_taka' => 'integer',
            'loyalty_discount_taka' => 'integer',
            'dues_added_taka' => 'integer',
            'tokens_spent' => 'integer',
            'tokens_per_taka_snapshot' => 'integer',
            'total_taka' => 'integer',
            'money_paid_taka' => 'integer',
            'refunded_taka' => 'integer',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id');
    }

    /** @return HasMany<CheckoutLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(CheckoutLine::class, 'checkout_id');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'checkout_id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'checkout_id');
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'checkout_id');
    }

    /** @return HasMany<PatientDue, $this> */
    public function paidDues(): HasMany
    {
        return $this->hasMany(PatientDue::class, 'paid_checkout_id');
    }
}
