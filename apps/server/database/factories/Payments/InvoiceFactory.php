<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the receipt of the paid gateway payment of a fresh paid 500 taka checkout, issued now, no PDF yet.
 * The person and the payment always follow the checkout (composite FKs).
 *
 * @extends Factory<Invoice>
 */
final class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'number' => 'RCT-2026-'.fake()->unique()->numerify('######'),
            'kind' => 'receipt',
            'checkout_id' => Checkout::factory()->paid(),
            // The payment that paid the checkout; a second plain paid payment would pass the total (WP-04 round 1).
            'payment_id' => fn (array $attributes) => Payment::query()->where('checkout_id', $attributes['checkout_id'])
                ->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->where('late_after_hold', false)->value('id')
                ?? Payment::factory()->paid()->create(['checkout_id' => $attributes['checkout_id']])->id,
            'refund_id' => null,
            'person_id' => fn (array $attributes) => Checkout::query()->whereKey($attributes['checkout_id'])->value('person_id'),
            'total_taka' => 500,
            'issued_at' => CarbonImmutable::now(),
            'pdf_file_id' => null,
        ];
    }
}
