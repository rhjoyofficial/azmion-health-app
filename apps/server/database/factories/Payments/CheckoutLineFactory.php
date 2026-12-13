<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: the 500 taka doctor service line of a fresh checkout (VAT exempt), payable to a doctor.
 * payee_id is polymorphic (no FK): a fresh uuid.
 *
 * @extends Factory<CheckoutLine>
 */
final class CheckoutLineFactory extends Factory
{
    protected $model = CheckoutLine::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'checkout_id' => Checkout::factory(),
            'kind' => 'doctor_service',
            'description' => 'Consult fee',
            'amount_taka' => 500,
            'vat_class' => 'exempt',
            'payee_type' => 'doctor',
            'payee_id' => fn (): string => (string) Str::uuid7(),
        ];
    }
}
