<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Models\PayoutHold;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open hold that the system set, because number and second step of a doctor login were both changed.
 *
 * @extends Factory<PayoutHold>
 */
final class PayoutHoldFactory extends Factory
{
    protected $model = PayoutHold::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['doctor_id' => Doctor::factory(), 'reason' => PayoutHold::RECOVERY, 'opened_at' => fn () => CarbonImmutable::now()];
    }
}
