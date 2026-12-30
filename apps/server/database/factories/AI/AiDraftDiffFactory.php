<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: the comparison of a new draft with a signed prescription version (any uuid: final_id has no FK).
 *
 * @extends Factory<AiDraftDiff>
 */
final class AiDraftDiffFactory extends Factory
{
    protected $model = AiDraftDiff::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'draft_id' => AiDraft::factory(),
            'final_type' => 'prescription_version',
            'final_id' => (string) Str::uuid7(),
            'diff_enc' => ['items' => []],
            'kept_count' => 3,
            'edited_count' => 1,
            'removed_count' => 0,
            'added_count' => 1,
            'computed_at' => CarbonImmutable::now(),
        ];
    }
}
