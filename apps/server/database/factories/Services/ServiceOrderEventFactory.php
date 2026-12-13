<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the first event of a fresh order (no from_status, to 'requested'), written by the system (no user).
 *
 * @extends Factory<ServiceOrderEvent>
 */
final class ServiceOrderEventFactory extends Factory
{
    protected $model = ServiceOrderEvent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'order_id' => ServiceOrder::factory(),
            'from_status' => null,
            'to_status' => 'requested',
            'by_user_id' => null,
            'note' => null,
            'at' => CarbonImmutable::now(),
        ];
    }
}
