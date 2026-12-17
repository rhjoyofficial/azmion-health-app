<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the first event of a new complaint (no from_status, now open), written by a staff login, visible to the
 * patient.
 *
 * @extends Factory<ComplaintEvent>
 */
final class ComplaintEventFactory extends Factory
{
    protected $model = ComplaintEvent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'complaint_id' => Complaint::factory(),
            'from_status' => null,
            'to_status' => 'open',
            'note_enc' => null,
            'by_user_id' => User::factory()->kind('staff'),
            'visible_to_patient' => true,
            'at' => CarbonImmutable::now(),
        ];
    }
}
