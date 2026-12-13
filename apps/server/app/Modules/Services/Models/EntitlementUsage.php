<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Services\EntitlementUsageFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One use of a package or plan benefit (spec/02 entitlement_usages). The database refuses a use past the bought count,
 * outside the source's active period or by someone not covered (plan-WP-05 decision 10, R2, R3, R19). source_id
 * is polymorphic (package_purchases or plan_subscriptions); booking_id points at Booking: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(EntitlementUsageFactory::class)]
final class EntitlementUsage extends Model
{
    /** @use HasFactory<EntitlementUsageFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'entitlement_usages';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'used_at' => 'immutable_datetime',
            'reversed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ServiceOrder, $this> */
    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class, 'service_order_id');
    }
}
