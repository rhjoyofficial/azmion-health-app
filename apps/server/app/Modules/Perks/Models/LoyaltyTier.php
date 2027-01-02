<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\LoyaltyTierFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A usage-based discount tier (spec/02 loyalty_tiers, FR-PAY-12, CR-09). Checkouts pin the tier, so its terms never
 * change after insert (plan-WP-05 R13): only the names, sort, valid_to and is_active do. Never on fee differences,
 * wallet top-ups or dues.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property list<string> $applies_to
 * @property int $discount_bp
 * @property bool $is_active
 * @property string $key
 * @property int|null $max_discount_taka
 * @property string $measure
 * @property string $name_bn
 * @property string $name_en
 * @property int $sort
 * @property int $threshold
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 */
#[UseFactory(LoyaltyTierFactory::class)]
final class LoyaltyTier extends Model
{
    /** @use HasFactory<LoyaltyTierFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'loyalty_tiers';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'threshold' => 'integer',
            'discount_bp' => 'integer',
            'max_discount_taka' => 'integer',
            'applies_to' => PgArray::class,
            'sort' => 'integer',
            'valid_from' => 'immutable_datetime',
            'valid_to' => 'immutable_datetime',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<LoyaltyStatus, $this> */
    public function statuses(): HasMany
    {
        return $this->hasMany(LoyaltyStatus::class, 'tier_id');
    }
}
