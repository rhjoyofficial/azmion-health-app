<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an undecided medicine item of a new draft; with no source line, and the mark that says so.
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
            'flags' => ['no_source'],
            'sort' => 1,
        ];
    }
}
