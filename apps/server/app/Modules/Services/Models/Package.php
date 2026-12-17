<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Services\PackageFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A prepaid package of benefits (spec/02 packages, FR-SVC-06). `benefits` keys end `_count` (a whole number >= 1) or
 * `_bp` (0 to 10000), plan-WP-05 R3.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PackageFactory::class)]
final class Package extends Model
{
    /** @use HasFactory<PackageFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'packages';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'price_taka' => 'integer',
            'validity_days' => 'integer',
            'benefits' => 'array',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<PackagePurchase, $this> */
    public function purchases(): HasMany
    {
        return $this->hasMany(PackagePurchase::class, 'package_id');
    }
}
