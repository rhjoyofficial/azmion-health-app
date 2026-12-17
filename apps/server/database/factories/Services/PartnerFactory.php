<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Admin\Models\Area;
use App\Modules\Services\Models\Partner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an active sample lab with no home upazila and no served areas. inUpazila() places it in a fresh upazila
 * that it also serves.
 *
 * @extends Factory<Partner>
 */
final class PartnerFactory extends Factory
{
    protected $model = Partner::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'lab',
            'name' => 'Sample '.fake()->unique()->lexify('??????').' Lab',
            'upazila_id' => null,
            'areas_served' => [],
            'phone' => null,
            'address' => null,
            'status' => 'active',
            'is_sample' => true,
        ];
    }

    /** lab, pharmacy, nursing, physio, clinic, hospital or insurer. */
    public function kind(string $kind): static
    {
        return $this->state(fn (array $attributes) => ['kind' => $kind]);
    }

    /** Based in a fresh upazila (with its parents), which it also serves. */
    public function inUpazila(): static
    {
        return $this->state(fn (array $attributes) => [
            'upazila_id' => Area::factory(),
            'areas_served' => fn (array $attributes): array => [(string) $attributes['upazila_id']],
        ]);
    }
}
