<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\WalletPayoutFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Wallet money that leaves (plan-WP-13 decision 29): back to the card of `payment_id`, or by hand to an account in the name of the payer.
 * The database refuses more than the payment gave to the wallet, an account that two people have not agreed to, and a payment by hand
 * without a reference or before `pay_after`.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $user_id
 * @property int $amount_taka
 * @property string|null $payment_id
 * @property string $status
 * @property string|null $account_name
 * @property string|null $account_enc
 * @property string|null $account_last4
 * @property CarbonImmutable|null $pay_after
 * @property string|null $reference
 * @property string|null $gateway_refund_no
 * @property string|null $gateway_refund_ref
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $next_check_at
 * @property int $checks
 * @property string|null $agreed_entry_id
 * @property string|null $end_entry_id
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $returned_at
 * @property string|null $return_entry_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(WalletPayoutFactory::class)]
final class WalletPayout extends Model
{
    /** @use HasFactory<WalletPayoutFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'wallet_payouts';

    protected $guarded = [];

    protected $hidden = ['account_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'account_enc' => 'encrypted',
            'pay_after' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'next_check_at' => 'immutable_datetime',
            'checks' => 'integer',
            'ended_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
