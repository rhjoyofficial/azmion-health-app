<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\RefundRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open request of the payer of a fresh paid basket.
 *
 * @extends Factory<RefundRequest>
 */
final class RefundRequestFactory extends Factory
{
    protected $model = RefundRequest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'checkout_id' => Checkout::factory()->paid(),
            'asked_by' => fn (array $attributes) => Checkout::query()->whereKey($attributes['checkout_id'])->value('payer_user_id'),
            'for_user_id' => fn (array $attributes) => $attributes['asked_by'],
            'reason' => 'I could not hear the doctor.',
            'status' => 'open',
        ];
    }
}
