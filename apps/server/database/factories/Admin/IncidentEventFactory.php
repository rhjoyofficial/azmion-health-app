<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\IncidentEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the first event of a new incident (no from_status), written by a staff login.
 *
 * @extends Factory<IncidentEvent>
 */
final class IncidentEventFactory extends Factory
{
    protected $model = IncidentEvent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'incident_id' => Incident::factory(),
            'from_status' => null,
            'to_status' => 'reported',
            'by_user_id' => User::factory()->kind('staff'),
            'at' => CarbonImmutable::now(),
        ];
    }
}
