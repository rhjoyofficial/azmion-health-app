<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\InvoiceLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the first line (consult fee, 500 taka, VAT exempt) of a fresh receipt.
 *
 * @extends Factory<InvoiceLine>
 */
final class InvoiceLineFactory extends Factory
{
    protected $model = InvoiceLine::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'invoice_id' => Invoice::factory(),
            'description' => 'Consult fee',
            'amount_taka' => 500,
            'vat_class' => 'exempt',
            'sort' => 1,
        ];
    }
}
