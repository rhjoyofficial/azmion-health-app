<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\Ingredient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Default: a free sample content with a made-up name.
 *
 * @extends Factory<Ingredient>
 */
final class IngredientFactory extends Factory
{
    protected $model = Ingredient::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['name' => fake()->unique()->lexify('content-??????'), 'never_remote' => false, 'is_sample' => true];
    }

    /** Never by telemedicine. */
    public function neverRemote(string $source = 'Test list'): static
    {
        return $this->state(['never_remote' => true, 'never_remote_source' => $source, 'law_group' => 'narcotic_or_psychotropic']);
    }

    /**
     * The contents a text of the old kind names ("Amoxicillin + Clavulanic Acid"), made when they are missing.
     *
     * @return list<string> ids
     */
    public static function named(string $names): array
    {
        return array_values(array_map(static function (string $name): string {
            $name = trim((string) preg_replace('/\s+/', ' ', mb_strtolower($name)));
            $known = Ingredient::query()->where('name', $name)->value('id')
                ?? DB::table('ingredient_names')->where('name', $name)->value('ingredient_id');

            return is_string($known) ? $known : Ingredient::factory()->create(['name' => $name])->id;
        }, preg_split('/[+\/,]|\sand\s/i', $names) ?: []));
    }
}
