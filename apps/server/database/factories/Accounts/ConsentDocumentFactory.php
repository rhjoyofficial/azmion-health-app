<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a draft of the sign-up tick 1 bundle (terms + privacy + recording + AI listening).
 *
 * @extends Factory<ConsentDocument>
 */
final class ConsentDocumentFactory extends Factory
{
    protected $model = ConsentDocument::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => 'terms',
            'audience' => 'patient',
            'purposes' => ['terms', 'privacy', 'recording', 'ai_listening'],
            // (key, version, locale) is unique; a unique version keeps many sample documents apart.
            'version' => fake()->unique()->numberBetween(1, 1_000_000),
            'locale' => 'bn',
            'title' => 'Terms of use',
            'body' => 'Sample consent text.',
            'signup_tick' => 1,
            'is_required' => true,
            'status' => 'draft',
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'published',
            'published_at' => CarbonImmutable::now(),
            'published_by' => User::factory()->kind('staff'),
        ]);
    }
}
