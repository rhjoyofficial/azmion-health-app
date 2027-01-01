<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Models\User;
use App\Modules\Admin\Models\Incident;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a newly reported low-severity incident with no consult or person, reported by a staff login. Only a reported one can be made:
 * what comes after are steps with their lines (Tests\Support\IncidentFixtures).
 * Numbers are random test numbers; the real number generator comes with its work package.
 *
 * @extends Factory<Incident>
 */
final class IncidentFactory extends Factory
{
    protected $model = Incident::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'number' => 'INC-T-'.Str::upper(Str::random(10)),
            'reported_by' => User::factory()->kind('staff'),
            'severity' => 'low',
            'category' => 'medication',
            'description_enc' => 'Sample incident description',
            'status' => 'reported',
        ];
    }
}
