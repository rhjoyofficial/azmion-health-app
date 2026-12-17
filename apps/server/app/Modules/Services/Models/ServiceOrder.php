<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Services\ServiceOrderFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order for a lab test, medicine, nursing or physio visit or a clinic visit (spec/02 service_orders, FR-SVC-01,
 * 03, 04, 10). Created requested; the status only moves forward (plan-WP-05 R2); never deleted. person_id,
 * prescription_version_id, consent_record_id and checkout_id point at other modules: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(ServiceOrderFactory::class)]
final class ServiceOrder extends Model
{
    /** @use HasFactory<ServiceOrderFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'service_orders';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scheduled_for' => 'immutable_datetime',
            'address_enc' => 'encrypted',
            'total_taka' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    /** @return HasMany<ServiceOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ServiceOrderItem::class, 'order_id');
    }

    /** @return HasMany<ServiceOrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ServiceOrderEvent::class, 'order_id');
    }
}
