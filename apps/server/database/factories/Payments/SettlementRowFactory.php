<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\SettlementImport;
use App\Modules\Payments\Models\SettlementRow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a 500 taka settlement line (fee 9) of a fresh import that matched no payment yet.
 *
 * @extends Factory<SettlementRow>
 */
final class SettlementRowFactory extends Factory
{
    protected $model = SettlementRow::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'import_id' => SettlementImport::factory(),
            'tran_id' => 'TRN-'.fake()->bothify('##########??'),
            'amount_taka' => 500,
            'fee_taka' => 9,
            'settled_on' => '2026-12-03',
            'payment_id' => null,
            'match_status' => 'missing_payment',
        ];
    }
}
