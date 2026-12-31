<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\CouponRedemptionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One use of a coupon on a checkout of its payer (spec/02 coupon_redemptions). The database refuses a use past the
 * coupon's limits or terms, keeps the discounts of a checkout equal to checkouts.coupon_discount_taka at commit, and
 * never deletes a row; reversed_at is set once (plan-WP-05 decision 7, R2, R4). checkout_id points at Payments: a
 * uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $checkout_id
 * @property string $coupon_id
 * @property string|null $device_fingerprint_hash
 * @property int $discount_taka
 * @property CarbonImmutable $redeemed_at
 * @property CarbonImmutable|null $reversed_at
 * @property string $user_id
 * @property string|null $reversed_as
 */
#[UseFactory(CouponRedemptionFactory::class)]
final class CouponRedemption extends Model
{
    /** @use HasFactory<CouponRedemptionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'coupon_redemptions';

    protected $guarded = [];

    protected $hidden = ['device_fingerprint_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'discount_taka' => 'integer',
            'device_fingerprint_hash' => Bytea::class,
            'redeemed_at' => 'immutable_datetime',
            'reversed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
