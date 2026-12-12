<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\EmergencyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a duty doctor opens a patient's record for 30 minutes while serving a consult.
 *
 * @extends Factory<EmergencyAccess>
 */
final class EmergencyAccessFactory extends Factory
{
    protected $model = EmergencyAccess::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $now = CarbonImmutable::now();

        return [
            'user_id' => User::factory()->kind('doctor'),
            'actor_role' => 'duty_doctor',
            'person_id' => Person::factory(),
            'context_type' => 'consult',
            'context_id' => (string) Str::uuid7(),
            'reason' => 'Patient unconscious on the call; allergy history needed now.',
            'opened_at' => $now,
            'expires_at' => $now->addMinutes(30),
            'admin_alerted_at' => $now,
        ];
    }
}
