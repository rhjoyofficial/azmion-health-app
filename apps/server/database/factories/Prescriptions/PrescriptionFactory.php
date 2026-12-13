<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Calls\Models\Consult;
use App\Modules\Prescriptions\Models\Prescription;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a draft prescription of a consult in progress, with that consult's patient and doctor. The number
 * generator (RX-YYYY-NNNNNN) comes with WP-17; the QR token is 128 random bits in base32 (26 characters).
 *
 * @extends Factory<Prescription>
 */
final class PrescriptionFactory extends Factory
{
    protected $model = Prescription::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory()->inProgress(),
            'person_id' => fn (array $attributes) => Consult::query()->whereKey($attributes['consult_id'])->value('person_id'),
            'doctor_id' => fn (array $attributes) => Consult::query()->whereKey($attributes['consult_id'])->value('doctor_id'),
            'number' => 'RX-2026-'.fake()->unique()->numerify('######'),
            'status' => 'draft',
            'current_version_id' => null,
            'qr_token' => strtoupper(Str::random(26)),
        ];
    }
}
