<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Services\PackagePurchaseFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bought package with its frozen benefits snapshot (spec/02 package_purchases). Created active; active ->
 * expired | refunded; never deleted (plan-WP-05 R2). person_id and checkout_id point at other modules.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PackagePurchaseFactory::class)]
final class PackagePurchase extends Model
{
    /** @use HasFactory<PackagePurchaseFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'package_purchases';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'benefits_snapshot' => 'array',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Package, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }
}
