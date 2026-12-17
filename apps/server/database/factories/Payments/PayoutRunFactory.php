<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Models\User;
use App\Modules\Payments\Models\PayoutRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an empty draft run for 1 Dec 2026 (total 0). Items added through PayoutItemFactory raise the total.
 *
 * @extends Factory<PayoutRun>
 */
final class PayoutRunFactory extends Factory
{
    protected $model = PayoutRun::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'scheduled_for' => '2026-12-01',
            'status' => 'draft',
            'created_by' => User::factory(),
            'approved_by' => null,
            'total_taka' => 0,
        ];
    }
}
