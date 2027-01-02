<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Services\ServiceOrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a service order: a partner service or a medicine (spec/02 service_order_items). The service belongs to
 * the order's partner and a medicine line sits only on a medicine order (database triggers).
 * A medicine line answers one line of the order's prescription, also one the doctor typed by hand (plan-WP-22, 022000).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $order_id
 * @property string|null $partner_service_id
 * @property string|null $medicine_id
 * @property string|null $prescription_item_id
 * @property string $name_snapshot
 * @property int $quantity
 * @property int $unit_price_taka
 * @property int $line_total_taka
 * @property bool|null $is_available
 * @property int|null $pieces
 */
#[UseFactory(ServiceOrderItemFactory::class)]
final class ServiceOrderItem extends Model
{
    /** @use HasFactory<ServiceOrderItemFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'service_order_items';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price_taka' => 'integer',
            'line_total_taka' => 'integer',
            'is_available' => 'boolean',
            'pieces' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ServiceOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class, 'order_id');
    }

    /** @return BelongsTo<PartnerService, $this> */
    public function partnerService(): BelongsTo
    {
        return $this->belongsTo(PartnerService::class, 'partner_service_id');
    }
}
