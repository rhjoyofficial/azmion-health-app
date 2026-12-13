<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Perks\CouponFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A discount code (spec/02 coupons, FR-BNC-04): a percent (value_bp) or a fixed amount (value_taka), never both.
 * The use limits are counted by the database under a no-op UPDATE of this row (plan-WP-05 decision 7).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(CouponFactory::class)]
final class Coupon extends Model
{
    /** @use HasFactory<CouponFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'coupons';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value_bp' => 'integer',
            'value_taka' => 'integer',
            'max_discount_taka' => 'integer',
            'min_spend_taka' => 'integer',
            'applies_to' => PgArray::class,
            'valid_from' => 'immutable_datetime',
            'valid_to' => 'immutable_datetime',
            'max_uses' => 'integer',
            'max_uses_per_user' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<CouponRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class, 'coupon_id');
    }
}
