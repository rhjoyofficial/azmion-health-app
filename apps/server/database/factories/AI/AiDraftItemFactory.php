<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an undecided medicine item of a new draft; source_segment_ids is left to the database default (empty).
 *
 * @extends Factory<AiDraftItem>
 */
final class AiDraftItemFactory extends Factory
{
    protected $model = AiDraftItem::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'draft_id' => AiDraft::factory(),
            'section' => 'medicine',
            'item_key' => 'med-'.Str::lower(Str::random(8)),
            'text_enc' => 'Sample item',
            'confidence_bp' => 8200,
            'sort' => 1,
        ];
    }
}
