<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\MedicineInteraction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a sample moderate interaction between two made-up generics (ordered so generic_a < generic_b).
 *
 * @extends Factory<MedicineInteraction>
 */
final class MedicineInteractionFactory extends Factory
{
    protected $model = MedicineInteraction::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $pair = [fake()->unique()->lexify('generic-??????'), fake()->unique()->lexify('generic-??????')];
        sort($pair);

        return [
            'generic_a' => $pair[0],
            'generic_b' => $pair[1],
            'severity' => 'moderate',
            'text_en' => 'Sample interaction text.',
            'is_sample' => true,
        ];
    }
}
