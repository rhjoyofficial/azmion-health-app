<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: one 300 taka line of a fresh order, for a service of that order's own partner.
 *
 * @extends Factory<ServiceOrderItem>
 */
final class ServiceOrderItemFactory extends Factory
{
    protected $model = ServiceOrderItem::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'order_id' => ServiceOrder::factory(),
            'partner_service_id' => fn (array $attributes) => PartnerService::factory()->create([
                'partner_id' => ServiceOrder::query()->whereKey($attributes['order_id'])->value('partner_id'),
            ])->id,
            'medicine_id' => null,
            'name_snapshot' => 'Sample blood test',
            'quantity' => 1,
            'unit_price_taka' => 300,
            'line_total_taka' => fn (array $attributes): int => (int) $attributes['quantity'] * (int) $attributes['unit_price_taka'],
        ];
    }
}
