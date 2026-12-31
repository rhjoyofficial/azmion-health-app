<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\BionicCustomerFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer of the Bionic shop, imported from the shop side (spec/02 bionic_customers, FR-BNC-01, 03). Shop facts come
 * IN (tier, type); the phone is kept only as a blind index (BlindIndex::PHONE). The tier and type keys are FKs.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $customer_type_key
 * @property CarbonImmutable $imported_at
 * @property bool $is_sample
 * @property string $perk_tier_key
 * @property string $phone_hash
 * @property string $shop_customer_ref
 */
#[UseFactory(BionicCustomerFactory::class)]
final class BionicCustomer extends Model
{
    /** @use HasFactory<BionicCustomerFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'bionic_customers';

    protected $guarded = [];

    protected $hidden = ['phone_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'phone_hash' => Bytea::class,
            'is_sample' => 'boolean',
            'imported_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PerkTier, $this> */
    public function perkTier(): BelongsTo
    {
        return $this->belongsTo(PerkTier::class, 'perk_tier_key', 'key');
    }

    /** @return BelongsTo<CustomerType, $this> */
    public function customerType(): BelongsTo
    {
        return $this->belongsTo(CustomerType::class, 'customer_type_key', 'key');
    }

    /** @return HasMany<BionicLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(BionicLink::class, 'bionic_customer_id');
    }
}
