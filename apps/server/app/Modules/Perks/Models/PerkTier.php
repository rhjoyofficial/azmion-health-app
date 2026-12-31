<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Database\Factories\Perks\PerkTierFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Bionic shop tier and the discount it gives on the service (spec/02 perk_tiers, FR-BNC-02). applies_to is a
 * non-empty subset of the checkout purpose types (plan-WP-05 R4).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property list<string> $applies_to
 * @property int $discount_bp
 * @property bool $is_active
 * @property string $key
 * @property int|null $max_discount_taka
 * @property string $name_bn
 * @property string $name_en
 */
#[UseFactory(PerkTierFactory::class)]
final class PerkTier extends Model
{
    /** @use HasFactory<PerkTierFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'perk_tiers';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'discount_bp' => 'integer',
            'max_discount_taka' => 'integer',
            'applies_to' => PgArray::class,
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<BionicCustomer, $this> */
    public function customers(): HasMany
    {
        return $this->hasMany(BionicCustomer::class, 'perk_tier_key', 'key');
    }
}
