<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a signed IPN for a fresh payment.
 *
 * @extends Factory<PaymentEvent>
 */
final class PaymentEventFactory extends Factory
{
    protected $model = PaymentEvent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory(),
            'source' => 'ipn',
            'payload' => ['status' => 'VALID'],
            'signature_ok' => true,
            'received_at' => CarbonImmutable::now(),
        ];
    }
}
