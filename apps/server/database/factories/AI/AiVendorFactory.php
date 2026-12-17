<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\AI\Models\AiVendor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an active external test vendor for the LLM capability, with a random key and env-variable name
 * (the reference seeder writes the three real rows: fake, self_hosted_stt, test_vendor).
 *
 * @extends Factory<AiVendor>
 */
final class AiVendorFactory extends Factory
{
    protected $model = AiVendor::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => 'vendor_'.Str::lower(Str::random(10)),
            'kind' => 'external',
            'capabilities' => ['llm'],
            'endpoint_env_key' => 'AI_TEST_'.Str::upper(Str::random(10)),
            'model' => null,
            'is_active' => true,
        ];
    }
}
